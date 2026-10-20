<?php

declare(strict_types=1);

namespace App\Tests;

use App\Command\ReadLogCommand;
use App\Log\LogReader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\Tui\Widget\InputWidget;
use Symfony\Component\Tui\Widget\SelectListWidget;

final class LogFilteringTest extends TestCase
{
    private string $path;
    private Tui $tui;
    private VirtualTerminal $terminal;
    private SelectListWidget $list;

    protected function setUp(): void
    {
        $this->path = tempnam(sys_get_temp_dir(), 'log-reader-filter-');
        file_put_contents($this->path, <<<'LOG'
            [2026-10-19T10:00:00+02:00] app.INFO: Application started. {"order_id":42} []
            [2026-10-19T10:00:05+02:00] doctrine.WARNING: Slow query. [] []
            [2026-10-19T10:00:07+02:00] app.ERROR: Payment failed. Échec. [] []
            LOG);
        $this->terminal = new VirtualTerminal(100, 20);
        $this->tui = new Tui(terminal: $this->terminal);
        $reader = new LogReader(maxEntries: 2);
        new ReadLogCommand($reader, $this->path)->configureTui($this->tui, $this->path);
        $this->tui->start();
        $this->tui->tick();
        $this->list = $this->tui->getFocus();
    }

    protected function tearDown(): void
    {
        $this->tui->stop();
        unlink($this->path);
    }

    #[DataProvider('queries')]
    public function testSearchesTheFileOnlyAfterSubmission(string $query, ?string $label): void
    {
        self::assertSame('10:00:07 ERROR', $this->list->getSelectedItem()['label']);
        $this->terminal->simulateInput('/');
        $filter = $this->tui->getFocus();
        self::assertInstanceOf(InputWidget::class, $filter);
        self::assertSame('', $filter->getValue());
        $this->terminal->simulateInput($query);
        $this->tui->tick();
        self::assertTrue($this->tui->isRunning());
        self::assertSame($query, $filter->getValue());
        self::assertSame('10:00:07 ERROR', $this->list->getSelectedItem()['label']);
        $this->terminal->simulateInput("\r");
        $this->tui->tick();
        self::assertSame($this->list, $this->tui->getFocus());
        self::assertSame($label, $this->list->getSelectedItem()['label'] ?? null);
    }

    public static function queries(): iterable
    {
        yield 'timestamp on older page' => ['10:00:00', '10:00:00 INFO'];
        yield 'context on older page' => ['order_id', '10:00:00 INFO'];
        yield 'title case' => ['rRoR', '10:00:07 ERROR'];
        yield 'Unicode case' => ['éCHEC', '10:00:07 ERROR'];
        yield 'q as text' => ['query', '10:00:05 WARNING'];
        yield 'no results' => ['missing', null];
    }

    public function testEscapeCancelsEditsAndClearingReturnsToLatestPage(): void
    {
        $this->terminal->simulateInput('/');
        $filter = $this->tui->getFocus();
        $this->terminal->simulateInput('order_id');
        $this->terminal->simulateInput("\r");
        $this->tui->tick();
        self::assertSame('10:00:00 INFO', $this->list->getSelectedItem()['label']);

        $this->terminal->simulateInput('/');
        $this->terminal->simulateInput('/');
        self::assertSame('order_id/', $filter->getValue());
        $this->terminal->simulateInput("\x1b");
        self::assertSame('order_id', $filter->getValue());
        self::assertSame($this->list, $this->tui->getFocus());
        self::assertSame('10:00:00 INFO', $this->list->getSelectedItem()['label']);

        $this->terminal->simulateInput('/');
        $this->terminal->simulateInput("\x15");
        $this->terminal->simulateInput("\r");
        $this->tui->tick();
        self::assertSame('10:00:07 ERROR', $this->list->getSelectedItem()['label']);
    }

    public function testPagesThroughMatchesWithoutDroppingTheCurrentPage(): void
    {
        $this->terminal->simulateInput('/');
        $this->terminal->simulateInput('10:00');
        $this->terminal->simulateInput("\r");
        $this->tui->tick();
        self::assertSame('10:00:07 ERROR', $this->list->getSelectedItem()['label']);
        $this->terminal->simulateInput("\x1b[D");
        $this->tui->tick();
        self::assertSame('10:00:05 WARNING', $this->list->getSelectedItem()['label']);
        $this->terminal->simulateInput("\x1b[D");
        $this->tui->tick();
        self::assertSame('10:00:00 INFO', $this->list->getSelectedItem()['label']);
        $this->terminal->simulateInput("\x1b[D");
        $this->tui->tick();
        self::assertSame('10:00:00 INFO', $this->list->getSelectedItem()['label']);
        $this->terminal->simulateInput("\x1b[C");
        $this->tui->tick();
        self::assertSame('10:00:05 WARNING', $this->list->getSelectedItem()['label']);
    }

    #[DataProvider('quitKeys')]
    public function testQuitRouting(string $key, bool $editing): void
    {
        if ($editing) {
            $this->terminal->simulateInput('/');
        }
        $this->terminal->simulateInput($key);

        self::assertFalse($this->tui->isRunning());
    }

    public static function quitKeys(): iterable
    {
        yield 'q while browsing' => ['q', false];
        yield 'Escape while browsing' => ["\x1b", false];
        yield 'Ctrl-C while browsing' => ["\x03", false];
        yield 'Ctrl-C while editing' => ["\x03", true];
    }
}
