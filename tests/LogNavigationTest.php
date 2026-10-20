<?php

declare(strict_types=1);

namespace App\Tests;

use App\Command\ReadLogCommand;
use App\Log\LogReader;
use App\Tui\LogDetailWidget;
use PHPUnit\Framework\TestCase;
use Revolt\EventLoop;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\Tui\Widget\SelectListWidget;

final class LogNavigationTest extends TestCase
{
    private string $path;
    private Tui $tui;
    private VirtualTerminal $terminal;

    protected function setUp(): void
    {
        $this->path = tempnam(sys_get_temp_dir(), 'log-reader-navigation-');
        $this->terminal = new VirtualTerminal(55, 12);
        $this->tui = new Tui(terminal: $this->terminal);
    }

    protected function tearDown(): void
    {
        $this->tui->stop();
        unlink($this->path);
    }

    public function testCrossingListEdgesLoadsFilePagesInsteadOfWrapping(): void
    {
        file_put_contents($this->path, "First\nSecond\nThird\nFourth\n");
        $this->start(new LogReader(maxEntries: 2));

        self::assertSame('Fourth', $this->selection());
        $this->terminal->simulateInput("\x1b[B");
        self::assertSame('Fourth', $this->selection());
        $this->terminal->simulateInput("\x1b[A");
        self::assertSame('Third', $this->selection());
        $this->terminal->simulateInput("\x1b[A");
        $this->tui->tick();
        self::assertSame('Second', $this->selection());
        $this->terminal->simulateInput("\x1b[B");
        $this->tui->tick();
        self::assertSame('Third', $this->selection());
    }

    public function testDetailScrollsToTheEndOfAClippedEntry(): void
    {
        file_put_contents($this->path, 'Start of record. ' . str_repeat('Diagnostic detail. ', 100) . "END-OF-RECORD\n");
        $this->start(new LogReader());

        self::assertStringNotContainsString('END-OF-RECORD', $this->selection());
        $list = $this->tui->getFocus();
        $this->terminal->simulateInput("\r");
        $detail = $this->tui->getFocus();
        self::assertInstanceOf(LogDetailWidget::class, $detail);
        $context = new RenderContext(55, 8);
        self::assertStringNotContainsString('END-OF-RECORD', implode("\n", $detail->render($context)));
        $this->terminal->simulateInput("\x1b[F");
        self::assertStringContainsString('END-OF-RECORD', implode("\n", $detail->render($context)));
        $this->terminal->simulateInput("\x1b");
        self::assertSame($list, $this->tui->getFocus());
    }

    public function testFollowingLatestPicksUpAppendsAndReopensRotatedFiles(): void
    {
        file_put_contents($this->path, "First\nSecond\n");
        $reader = new LogReader(maxEntries: 2);
        new ReadLogCommand($reader, $this->path)->configureTui($this->tui, $this->path, $reader->readPage($this->path));
        $phase = 0;
        $rotated = $this->path . '.1';
        EventLoop::delay(0.05, function (): void {
            file_put_contents($this->path, "Appended\n", \FILE_APPEND);
        });
        $watcher = EventLoop::repeat(0.05, function () use (&$phase, $rotated): void {
            if ($phase === 0 && $this->selection() === 'Appended') {
                $this->terminal->simulateInput("\x1b[A");
                self::assertSame('Second', $this->selection());
                rename($this->path, $rotated);
                file_put_contents($this->path, "After rotation\n");
                $phase = 1;

                return;
            }
            if ($phase === 1) {
                self::assertSame('Second', $this->selection());
                $this->terminal->simulateInput("\x1b[F");
                $phase = 2;

                return;
            }
            if ($phase === 2 && $this->selection() === 'After rotation') {
                $phase = 3;
                $this->tui->stop();
            }
        });
        $timeout = EventLoop::delay(5, $this->tui->stop(...));
        try {
            $this->tui->run();
            self::assertSame(3, $phase);
        } finally {
            EventLoop::cancel($watcher);
            EventLoop::cancel($timeout);
            if (is_file($rotated)) {
                unlink($rotated);
            }
        }
    }

    private function start(LogReader $reader): void
    {
        new ReadLogCommand($reader, $this->path)->configureTui($this->tui, $this->path);
        $this->tui->start();
        $this->tui->tick();
    }

    private function selection(): string
    {
        $list = $this->tui->getFocus();
        self::assertInstanceOf(SelectListWidget::class, $list);

        return $list->getSelectedItem()['description'] ?? '';
    }
}
