<?php

declare(strict_types=1);

namespace App\Tests;

use App\Command\ReadLogCommand;
use App\Log\LogReader;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class ReadLogCommandTest extends TestCase
{
    public function testMissingFileFailsBeforeOpeningTheTerminal(): void
    {
        $command = new CommandTester(new Command(code: new ReadLogCommand(new LogReader(), __DIR__ . '/../samples/demo.log')));

        self::assertSame(Command::FAILURE, $command->execute(['file' => __DIR__ . '/missing.log']));
        self::assertStringContainsString('Cannot read log file:', $command->getDisplay());
    }

    public function testEmptyFileReportsNoEntriesWithoutOpeningTheTerminal(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'log-reader-');
        try {
            $command = new CommandTester(new Command(code: new ReadLogCommand(new LogReader(), __DIR__ . '/../samples/demo.log')));

            self::assertSame(Command::SUCCESS, $command->execute(['file' => $path]));
            self::assertStringContainsString('No log entries found.', $command->getDisplay());
        } finally {
            unlink($path);
        }
    }
}
