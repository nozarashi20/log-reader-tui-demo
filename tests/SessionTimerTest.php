<?php

declare(strict_types=1);

namespace App\Tests;

use App\Command\ReadLogCommand;
use App\Log\LogReader;
use PHPUnit\Framework\TestCase;
use Revolt\EventLoop;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\Tui\Widget\InputWidget;
use Symfony\Component\Tui\Widget\SelectListWidget;

final class SessionTimerTest extends TestCase
{
    public function testTimerAdvancesWhileIdleAndWhileEditingWithoutChangingFocusOrSelection(): void
    {
        $terminal = new VirtualTerminal(120, 20);
        $tui = new Tui(terminal: $terminal);
        $reader = new LogReader();
        $path = __DIR__ . '/../samples/demo.log';
        new ReadLogCommand($reader, $path)->configureTui($tui, $path, $reader->readPage($path));
        $list = $tui->getFocus();
        self::assertInstanceOf(SelectListWidget::class, $list);
        $initialSelection = $list->getSelectedItem();
        $idleSecond = null;
        $editedSelection = null;
        $filter = null;
        $completed = false;

        $watcher = EventLoop::repeat(0.05, static function () use ($terminal, $tui, $list, $initialSelection, &$idleSecond, &$editedSelection, &$filter, &$completed): void {
            preg_match_all('/Session: (\d+)s/', AnsiUtils::stripAnsiCodes($terminal->getOutput()), $matches);
            if ($matches[1] === []) {
                return;
            }
            $seconds = (int) $matches[1][array_key_last($matches[1])];
            if ($seconds === 0) {
                return;
            }

            if ($idleSecond === null) {
                self::assertSame($list, $tui->getFocus());
                self::assertSame($initialSelection, $list->getSelectedItem());
                $idleSecond = $seconds;
                $terminal->simulateInput('/query');
                $filter = $tui->getFocus();
                self::assertInstanceOf(InputWidget::class, $filter);
                $editedSelection = $list->getSelectedItem();
                self::assertNotNull($editedSelection);

                return;
            }

            if ($seconds <= $idleSecond) {
                return;
            }
            self::assertSame($filter, $tui->getFocus());
            self::assertSame('query', $filter->getValue());
            self::assertSame($editedSelection, $list->getSelectedItem());
            $terminal->simulateInput("\r");
            self::assertSame($list, $tui->getFocus());
            $terminal->simulateInput("\x1b[B");
            self::assertNotNull($list->getSelectedItem());
            $terminal->simulateInput('q');
            $completed = true;
        });
        $timeout = EventLoop::delay(5, $tui->stop(...));

        try {
            $tui->run();

            self::assertTrue($completed, 'The timer must redraw without input and continue while the query has focus.');
            self::assertFalse($tui->isRunning());
        } finally {
            $tui->stop();
            EventLoop::cancel($watcher);
            EventLoop::cancel($timeout);
        }
    }
}
