<?php

declare(strict_types=1);

namespace App\Tests;

use App\Kernel;
use App\Log\LogReader;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

final class LoggingIntegrationTest extends TestCase
{
    public function testContainerWiresCommandsAndWritesReadableMonologRecords(): void
    {
        $directory = sys_get_temp_dir() . '/log-reader-' . bin2hex(random_bytes(8));
        $previousLogDir = $_SERVER['APP_LOG_DIR'] ?? null;
        $previousCacheDir = $_SERVER['APP_CACHE_DIR'] ?? null;
        $_SERVER['APP_LOG_DIR'] = $directory;
        $_SERVER['APP_CACHE_DIR'] = $directory . '/cache';
        $kernel = new Kernel('test', true);

        try {
            $application = new Application($kernel);
            $generator = new CommandTester($application->find('app:generate-logs'));
            self::assertSame(Command::INVALID, $generator->execute(['--count' => 0]));
            self::assertSame(Command::SUCCESS, $generator->execute(['--count' => 12]));
            self::assertStringStartsWith('[', file_get_contents($directory . '/test.log'));
            $entries = new LogReader()->read($directory . '/test.log')->entries;
            $appEntries = array_values(array_filter($entries, static fn ($entry) => $entry->channel === 'app'));

            self::assertCount(12, $appEntries);
            self::assertSame('Order processed.', $appEntries[0]->message);
            self::assertSame(1, $appEntries[0]->context['order_id']);
            self::assertSame('WARNING', $appEntries[10]->level);
            self::assertStringContainsString('Payment service unavailable.', $appEntries[11]->context['exception']);

            self::assertSame(Command::SUCCESS, $generator->execute([]));
            self::assertStringContainsString('Appended 600 demo records', $generator->getDisplay());
            self::assertNotNull(new LogReader()->readPage($directory . '/test.log')->previousCursor);

            $reader = new CommandTester($application->find('app:read-log'));
            $empty = $directory . '/empty.log';
            file_put_contents($empty, '');
            self::assertSame(Command::SUCCESS, $reader->execute(['file' => $empty]));
            self::assertStringContainsString('No log entries found.', $reader->getDisplay());
        } finally {
            $kernel->shutdown();
            if ($previousLogDir === null) {
                unset($_SERVER['APP_LOG_DIR']);
            } else {
                $_SERVER['APP_LOG_DIR'] = $previousLogDir;
            }
            if ($previousCacheDir === null) {
                unset($_SERVER['APP_CACHE_DIR']);
            } else {
                $_SERVER['APP_CACHE_DIR'] = $previousCacheDir;
            }
            new Filesystem()->remove($directory);
        }
    }
}
