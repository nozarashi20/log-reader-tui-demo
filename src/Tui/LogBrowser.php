<?php

declare(strict_types=1);

namespace App\Tui;

use App\Log\LogEntry;
use App\Log\LogReader;
use App\Log\LogReadPage;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\Tui\Event\InputEvent;
use Symfony\Component\Tui\Input\Key;
use Symfony\Component\Tui\Input\Keybindings;
use Symfony\Component\Tui\Style\Style;
use Symfony\Component\Tui\Tui;
use Symfony\Component\Tui\Widget\ContainerWidget;
use Symfony\Component\Tui\Widget\InputWidget;
use Symfony\Component\Tui\Widget\SelectListWidget;
use Symfony\Component\Tui\Widget\TextWidget;
use Symfony\Component\Tui\Widget\Util\StringUtils;

#[Exclude]
final class LogBrowser
{
    private readonly ContainerWidget $browser;
    private readonly ContainerWidget $detailScreen;
    private readonly TextWidget $title;
    private readonly TextWidget $status;
    private readonly TextWidget $detailTitle;
    private readonly InputWidget $filter;
    private readonly SelectListWidget $list;
    private readonly LogDetailWidget $detail;
    private readonly Keybindings $keys;

    /** @var list<LogEntry> */
    private array $entries = [];
    private ?int $older = null;
    private ?int $newer = null;
    private int $endOffset = 0;
    private string $query = '';
    private string $notice = '';
    /** @var array{dev: int, ino: int, size: int, mtime: int, ctime: int}|null */
    private ?array $source = null;
    /** @var \Generator<int, null, mixed, void>|null */
    private ?\Generator $scan = null;
    private int $seconds = 0;
    private int $startedAt;

    public function __construct(
        private readonly LogReader $reader,
        private readonly string $path,
        private readonly Tui $tui,
    ) {
        $this->title = new TextWidget('Log reader')->setStyle(new Style(bold: true));
        $this->status = new TextWidget('Session: 0s');
        $this->filter = new InputWidget()->setPrompt('Search file: ');
        $this->list = new SelectListWidget([], maxVisible: 8)->expandVertically(true);
        $this->detailTitle = new TextWidget('')->setStyle(new Style(bold: true));
        $this->detail = new LogDetailWidget();
        $this->keys = new Keybindings([
            'up' => [Key::UP, Key::PAGE_UP, Key::LEFT],
            'down' => [Key::DOWN, Key::PAGE_DOWN, Key::RIGHT],
            'latest' => [Key::END],
            'details' => [Key::ENTER],
            'search' => ['/'],
            'cancel' => [Key::ESCAPE],
            'quit' => ['q'],
            'interrupt' => ['ctrl+c'],
        ]);
        $this->browser = new ContainerWidget()
            ->add($this->title)
            ->add($this->filter)
            ->add($this->list)
            ->add($this->status)
            ->add(new TextWidget("Up/Down: previous/next entry | Left/Right: scroll\nEnter: details | /: search file | End: latest | q: quit"));
        $this->detailScreen = new ContainerWidget()
            ->add($this->detailTitle)
            ->add($this->detail)
            ->add(new TextWidget('Up/Down, PgUp/PgDn: scroll | Home/End: jump | Esc: back'));
    }

    public function mount(?LogReadPage $page = null): void
    {
        $this->source = $this->fileState();
        $this->startedAt = hrtime(true);
        if ($page === null) {
            $this->requestPage(null, false, '');
        } else {
            $this->showPage($page, false, '');
        }
        $this->filter->onSubmit(function (): void {
            $this->tui->setFocus($this->list);
            $this->requestPage(null, false, $this->filter->getValue());
        });
        $this->filter->onCancel(function (): void {
            $this->filter->setValue($this->query);
            $this->tui->setFocus($this->list);
            $this->setNotice('');
        });
        $this->tui->add($this->browser)->setFocus($this->list);
        $this->tui->addListener($this->handleInput(...));
        $this->tui->onTick($this->tick(...));
    }

    private function handleInput(InputEvent $event): void
    {
        $data = $event->getData();
        $focus = $this->tui->getFocus();
        if ($this->keys->matches($data, 'interrupt')) {
            $event->stopPropagation();
            $this->quit();

            return;
        }
        if ($focus === $this->detail) {
            if ($this->keys->matches($data, 'cancel')) {
                $event->stopPropagation();
                $this->tui->remove($this->detailScreen)->add($this->browser)->setFocus($this->list);
                $this->detail->setText('');
            } elseif ($this->keys->matches($data, 'quit')) {
                $event->stopPropagation();
                $this->quit();
            }

            return;
        }
        if ($focus !== $this->list) {
            return;
        }

        $index = $this->selectedIndex();
        $handled = match (true) {
            $this->keys->matches($data, 'quit') => $this->quit(),
            $this->keys->matches($data, 'cancel') => $this->cancel(),
            $this->keys->matches($data, 'search') => $this->openSearch(),
            $this->keys->matches($data, 'latest') => $this->requestPage(null, false, $this->query),
            $this->scan !== null => null,
            $this->keys->matches($data, 'details') => $this->openDetail($index),
            $index === 0 && $this->keys->matches($data, 'up') => $this->movePage(false),
            $index === \count($this->entries) - 1 && $this->keys->matches($data, 'down') => $this->movePage(true),
            default => false,
        };
        if ($handled !== false) {
            $event->stopPropagation();
        }
    }

    private function selectedIndex(): ?int
    {
        $item = $this->list->getSelectedItem();

        return $item === null ? null : (int) $item['value'];
    }

    private function openSearch(): void
    {
        $this->scan = null;
        $this->filter->setValue($this->query);
        $this->setNotice('Enter: search the file | Esc: cancel | Ctrl-U: clear');
        $this->tui->setFocus($this->filter);
    }

    private function openDetail(?int $index): void
    {
        if ($index === null) {
            return;
        }
        $entry = $this->entries[$index];
        $this->detailTitle->setText($entry->label());
        $this->detail->setText(StringUtils::stripControlBytes($entry->description()));
        $this->tui->remove($this->browser)->add($this->detailScreen)->setFocus($this->detail);
    }

    private function quit(): void
    {
        $this->scan = null;
        $this->tui->stop();
    }

    private function cancel(): void
    {
        if ($this->scan === null) {
            $this->quit();

            return;
        }
        $this->scan = null;
        $this->filter->setValue($this->query);
        $this->setNotice('Cancelled');
    }

    private function movePage(bool $forward): void
    {
        $cursor = $forward ? $this->newer : $this->older;
        if ($cursor === null) {
            $this->setNotice($forward ? 'End of log' : 'Beginning of log');

            return;
        }
        $this->requestPage($cursor, $forward, $this->query);
    }

    private function requestPage(?int $cursor, bool $forward, string $query): void
    {
        $this->scan = $this->loadPage($cursor, $forward, $query);
        $this->setNotice($query === '' ? 'Loading page...' : 'Searching file... Esc: cancel');
    }

    /** @return \Generator<int, null, mixed, void> */
    private function loadPage(?int $cursor, bool $forward, string $query): \Generator
    {
        $source = $this->fileState();
        if ($cursor !== null && !$this->sameFile($source, $this->source, $this->endOffset)) {
            $cursor = null;
            $forward = false;
        }
        $page = yield from $this->reader->scanPage($this->path, $cursor, $forward, $query);
        if (!$this->sameFile($this->fileState(), $source, $page->endOffset)) {
            throw new \RuntimeException('The log changed during the scan. Press End to reload.');
        }
        $this->source = $source;
        $this->endOffset = $page->endOffset;
        if ($cursor !== null && $page->entries === []) {
            if ($forward) {
                $this->newer = null;
            } else {
                $this->older = null;
            }
            $this->setNotice($forward ? 'No newer entries' : 'No older entries');

            return;
        }
        $this->showPage($page, $forward, $query);
    }

    private function showPage(LogReadPage $page, bool $forward, string $query): void
    {
        $this->entries = $page->entries;
        $this->older = $page->previousCursor;
        $this->newer = $page->nextCursor;
        $this->endOffset = $page->endOffset;
        $this->query = $query;
        $items = [];
        foreach ($this->entries as $index => $entry) {
            $items[] = [
                'value' => (string) $index,
                'label' => StringUtils::stripControlBytes($entry->label()),
                'description' => mb_strimwidth(StringUtils::stripControlBytes($entry->description()), 0, 140, '…'),
            ];
        }
        $this->list->setItems($items);
        if (!$forward && $items !== []) {
            $this->list->setSelectedIndex(\count($items) - 1);
        }
        $this->title->setText(\sprintf('Log reader | %s on this page: %d', $query === '' ? 'Entries' : 'Matches', \count($items)));
        $this->setNotice($items === [] ? ($query === '' ? 'Waiting for log entries' : 'No matches in the file') : '');
    }

    private function tick(): ?bool
    {
        $seconds = (int) ((hrtime(true) - $this->startedAt) / 1_000_000_000);
        if ($seconds !== $this->seconds) {
            $this->seconds = $seconds;
            $this->renderStatus();
            if ($this->scan === null && $this->isFollowing()) {
                $this->refreshLatest();
            }
        }
        if ($this->scan !== null) {
            try {
                // Leave time for keyboard input and rendering between batches.
                $deadline = hrtime(true) + 5_000_000;
                while ($this->scan->valid()) {
                    $this->scan->next();
                    if (hrtime(true) >= $deadline) {
                        return true;
                    }
                }
                $this->scan = null;
            } catch (\RuntimeException $exception) {
                $this->scan = null;
                $this->filter->setValue($this->query);
                $this->setNotice(StringUtils::stripControlBytes($exception->getMessage()));
            }
        }

        return $this->scan === null ? null : true;
    }

    private function isFollowing(): bool
    {
        return $this->query === ''
            && $this->newer === null
            && $this->tui->getFocus() === $this->list
            && ($this->entries === [] || $this->selectedIndex() === \count($this->entries) - 1);
    }

    private function refreshLatest(): void
    {
        $current = $this->fileState();
        if ($current === null) {
            $this->setNotice('Waiting for the log file');

            return;
        }
        if ($current['size'] !== $this->endOffset || $current !== $this->source) {
            $this->requestPage(null, false, '');
        }
    }

    /** @return array{dev: int, ino: int, size: int, mtime: int, ctime: int}|null */
    private function fileState(): ?array
    {
        clearstatcache(true, $this->path);
        $stat = @stat($this->path);

        return $stat === false ? null : [
            'dev' => $stat['dev'],
            'ino' => $stat['ino'],
            'size' => $stat['size'],
            'mtime' => $stat['mtime'],
            'ctime' => $stat['ctime'],
        ];
    }

    private function sameFile(?array $current, ?array $previous, int $minimumSize): bool
    {
        return $current !== null && $previous !== null
            && $current['dev'] === $previous['dev']
            && $current['ino'] === $previous['ino']
            && $current['size'] >= $minimumSize;
    }

    private function setNotice(string $notice): void
    {
        $this->notice = $notice;
        $this->renderStatus();
    }

    private function renderStatus(): void
    {
        $status = $this->notice;
        if ($status === '') {
            $status = $this->isFollowing() ? 'Following latest' : 'Browsing';
        }
        $this->status->setText(\sprintf('Session: %ds | %s', $this->seconds, $status));
    }
}
