<?php

declare(strict_types=1);

namespace App\Tests;

use App\Log\LogReader;
use Monolog\Formatter\LineFormatter;
use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LogReaderTest extends TestCase
{
    private string $path;

    protected function setUp(): void
    {
        $this->path = tempnam(sys_get_temp_dir(), 'log-reader-');
    }

    protected function tearDown(): void
    {
        unlink($this->path);
    }

    public function testReadsActualMonologOutputWithContextAndExtra(): void
    {
        $record = new LogRecord(
            new \DateTimeImmutable('2026-10-19T10:00:00.123456+02:00'),
            'request',
            Level::Error,
            "Échec | retry later.\nNext line.",
            ['order_id' => 42, 'exception' => new \RuntimeException('Service unavailable.'), 'nested' => ['text' => 'suffix {} [] "quoted" \\']],
            ['request_id' => 'abc', 'nested' => ['text' => 'braces } [ and "quoted" \\']],
        );
        $line = new LineFormatter()->setDateFormat('Y-m-d\\TH:i:s.uP')->format($record);
        file_put_contents($this->path, str_replace("\n", "\r\n", $line) . "\r\n" . self::record());

        $entries = new LogReader()->read($this->path)->entries;

        self::assertCount(2, $entries);
        self::assertSame('2026-10-19T10:00:00.123456+02:00', $entries[0]->timestamp);
        self::assertSame('ERROR', $entries[0]->level);
        self::assertSame('request', $entries[0]->channel);
        self::assertSame('Échec | retry later. Next line.', $entries[0]->message);
        self::assertSame(42, $entries[0]->context['order_id']);
        self::assertStringContainsString('Service unavailable.', $entries[0]->context['exception']);
        self::assertSame($record->context['nested'], $entries[0]->context['nested']);
        self::assertSame($record->extra, $entries[0]->extra);
        self::assertSame('INFO', $entries[1]->level);
        self::assertSame([], $entries[1]->context);
        self::assertSame([], $entries[1]->extra);
    }

    public function testMessagesCanContainBracesQuotesAndJsonLikeSuffixes(): void
    {
        $messages = ['Ends with {} []', 'Unclosed { bracket [', 'A "quoted" message', 'Backslash \\', 'Trailing space ', 'component.ERROR: a message, not a new channel'];
        file_put_contents($this->path, implode('', array_map(self::record(...), $messages)));

        self::assertSame($messages, array_column(new LogReader()->read($this->path)->entries, 'message'));
    }

    public function testEmptyFileHasNoEntries(): void
    {
        self::assertSame([], new LogReader()->read($this->path)->entries);
    }

    public function testMissingFileReportsAnError(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Cannot read log file:');

        new LogReader()->read($this->path . '.missing');
    }

    #[DataProvider('invalidEntries')]
    public function testInvalidEntryReportsItsLineNumber(string $line): void
    {
        file_put_contents($this->path, self::record() . $line);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Invalid Monolog line record on line 2.');

        new LogReader()->read($this->path)->entries;
    }

    public static function invalidEntries(): iterable
    {
        yield 'text format' => ['2026-10-19 10:00:00|INFO|Started.'];
        yield 'JSON record' => ['{"message":"Started.","level":200,"level_name":"INFO","channel":"app","datetime":"2026-10-19T10:00:00+02:00"}'];
        yield 'excessive JSON depth' => [str_replace(' [] []', ' ' . str_repeat('[', 33) . '0' . str_repeat(']', 33) . ' []', self::record())];
        yield 'missing fields' => ['{}'];
        yield 'scalar' => ['42'];
        yield 'unknown level' => [str_replace('.INFO:', '.UNKNOWN:', self::record())];
        yield 'invalid date' => [str_replace('2026-10-19T10:00:00+02:00', 'not-a-date', self::record())];
        yield 'invalid calendar date' => [str_replace('2026-10-19', '2026-02-30', self::record())];
        yield 'invalid context' => [str_replace(' [] []', ' {"broken":} []', self::record())];
        yield 'invalid extra' => [str_replace(' [] []', ' [] {"broken":}', self::record())];
        yield 'scalar context' => [str_replace(' [] []', ' 42 []', self::record())];
        yield 'unterminated string' => [str_replace(' [] []', ' {"text":"broken} []', self::record())];
        yield 'missing data' => [str_replace(' [] []', '', self::record())];
    }

    public function testSuppliedSampleHasEnoughEntriesToScroll(): void
    {
        self::assertGreaterThan(8, \count(new LogReader()->read(\dirname(__DIR__) . '/samples/demo.log')->entries));
    }

    public function testKeepsTheLatestEntriesInFileOrder(): void
    {
        $handle = fopen($this->path, 'wb');
        for ($i = 1; $i <= 20; ++$i) {
            fwrite($handle, self::record('Entry ' . $i));
        }
        fclose($handle);

        $result = new LogReader(maxEntries: 3)->read($this->path);

        self::assertSame(20, $result->totalEntries);
        self::assertSame(['Entry 18', 'Entry 19', 'Entry 20'], array_column($result->entries, 'message'));
    }

    public function testByteBudgetCanRetainFewerEntriesThanTheEntryLimit(): void
    {
        $record = self::record();
        file_put_contents($this->path, str_repeat($record, 10));

        $result = new LogReader(
            maxEntries: 100,
            maxRetainedBytes: \strlen($record) * 2,
            maxRecordBytes: \strlen($record),
        )->read($this->path);

        self::assertSame(10, $result->totalEntries);
        self::assertCount(2, $result->entries);
    }

    public function testRecordAtTheSizeLimitIsAccepted(): void
    {
        $record = self::record();
        file_put_contents($this->path, $record);

        $result = new LogReader(maxRecordBytes: \strlen($record))->read($this->path);

        self::assertCount(1, $result->entries);
    }

    public function testRecordWithoutFinalNewlineIsAccepted(): void
    {
        file_put_contents($this->path, rtrim(self::record(), "\n"));

        self::assertCount(1, new LogReader()->read($this->path)->entries);
    }

    public function testOversizedLineIsRejectedBeforeParsing(): void
    {
        file_put_contents($this->path, self::record() . str_repeat('x', 100_000));
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Log record on line 2 exceeds the 1024-byte limit.');

        new LogReader(maxRecordBytes: 1024)->read($this->path);
    }

    public function testByteBudgetMustFitOneRecord(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new LogReader(maxRetainedBytes: 100, maxRecordBytes: 200);
    }

    public function testPagesInBothDirectionsWithoutLosingRecordsAtBlockBoundaries(): void
    {
        $first = self::record('First');
        $second = self::record(str_repeat('a', 20_000));
        $third = rtrim(self::record('Third'), "\n");
        file_put_contents($this->path, $first . "\n" . $second . $third);
        $reader = new LogReader(maxEntries: 2);

        $latest = $reader->readPage($this->path);
        self::assertSame([str_repeat('a', 20_000), 'Third'], array_column($latest->entries, 'message'));
        self::assertSame(\strlen($first) + 1, $latest->previousCursor);
        self::assertNull($latest->nextCursor);
        self::assertSame(\strlen($first . "\n" . $second . $third), $latest->endOffset);

        $earliest = $reader->readPage($this->path, $latest->previousCursor);
        self::assertSame(['First'], array_column($earliest->entries, 'message'));
        self::assertNull($earliest->previousCursor);
        self::assertSame(\strlen($first), $earliest->nextCursor);

        $again = $reader->readPage($this->path, $earliest->nextCursor, forward: true);
        self::assertEquals($latest->entries, $again->entries);
        self::assertNull($again->nextCursor);
    }

    public function testPageSearchFindsHistoricalAndUnstructuredEntries(): void
    {
        $recent = self::record('Recent');
        file_put_contents(
            $this->path,
            self::record('Historical ÉCHEC')
            . "An older line outside Monolog contains échec.\r\n"
            . str_repeat($recent, 600),
        );
        $reader = new LogReader(maxEntries: 1);

        self::assertSame('Recent', $reader->readPage($this->path)->entries[0]->message);
        $latestMatch = $reader->readPage($this->path, query: 'éCHEC');
        self::assertSame('An older line outside Monolog contains échec.', $latestMatch->entries[0]->description());
        self::assertSame('LOG', $latestMatch->entries[0]->label());
        self::assertNull($latestMatch->nextCursor);

        $earlierMatch = $reader->readPage($this->path, $latestMatch->previousCursor, query: 'éCHEC');
        self::assertSame('Historical ÉCHEC', $earlierMatch->entries[0]->message);
        self::assertNull($earlierMatch->previousCursor);
        self::assertEquals($latestMatch->entries, $reader->readPage($this->path, $earlierMatch->nextCursor, forward: true, query: 'éCHEC')->entries);
        self::assertSame('Historical ÉCHEC', $reader->readPage($this->path, forward: true, query: '2026-10-19T10:00:00')->entries[0]->message);
        self::assertSame([], $reader->readPage($this->path, query: 'no matching entries')->entries);
    }

    public function testPageBudgetLeavesTheNextRecordAvailable(): void
    {
        $first = self::record('First');
        $second = self::record('Second');
        $budget = max(\strlen($first), \strlen($second));
        file_put_contents($this->path, $first . $second);
        $reader = new LogReader(maxRetainedBytes: $budget, maxRecordBytes: $budget);

        $latest = $reader->readPage($this->path);
        self::assertSame(['Second'], array_column($latest->entries, 'message'));
        $earliest = $reader->readPage($this->path, $latest->previousCursor);
        self::assertSame(['First'], array_column($earliest->entries, 'message'));
        self::assertSame(\strlen($first), $earliest->nextCursor);
    }

    public function testSearchMatchesBeyondThePreviewOfAnOversizedRecord(): void
    {
        $first = self::record('First');
        $giant = 'Preview ' . str_repeat('p', 16_375) . 'ÉCHEC across the boundary' . str_repeat('q', 80_000) . "\n";
        file_put_contents($this->path, $first . $giant . self::record('Third'));
        $reader = new LogReader(maxEntries: 1);

        $scan = $reader->scanPage($this->path, query: 'échec across');
        $progress = iterator_count($scan);
        self::assertGreaterThan(1, $progress);
        $page = $scan->getReturn();
        self::assertStringStartsWith('[Truncated log entry] Preview ', $page->entries[0]->message);
        self::assertLessThan(1_100, \strlen($page->entries[0]->message));
        self::assertSame(\strlen($first), $page->previousCursor);
        self::assertEquals($page->entries, $reader->readPage($this->path, forward: true, query: 'échec across')->entries);
    }

    public function testDisplayEscapesTerminalControlsInUnstructuredText(): void
    {
        file_put_contents($this->path, "Plain\x1b[31m\x7f\xc2\x9btext\n");

        $entry = new LogReader()->readPage($this->path)->entries[0];
        self::assertSame('Plain\\u001b[31m\\u007f\\u009btext', $entry->description());
    }

    public function testForwardScanSkipsTheContinuationOfAnAppendedPartialRecord(): void
    {
        $first = rtrim(self::record('First'), "\n");
        file_put_contents($this->path, $first);
        $reader = new LogReader();
        $latest = $reader->readPage($this->path);
        self::assertSame(['First'], array_column($latest->entries, 'message'));

        file_put_contents($this->path, " continuation\n" . self::record('Second'), \FILE_APPEND);
        $appended = $reader->readPage($this->path, $latest->endOffset, forward: true);
        self::assertSame(['Second'], array_column($appended->entries, 'message'));
    }

    private static function record(string $message = 'Started.'): string
    {
        return new LineFormatter()->format(new LogRecord(
            new \DateTimeImmutable('2026-10-19T10:00:00+02:00'),
            'app',
            Level::Info,
            $message,
        ));
    }
}
