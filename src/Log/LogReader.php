<?php

declare(strict_types=1);

namespace App\Log;

use Monolog\Level;

final readonly class LogReader
{
    private const int BLOCK_BYTES = 16_384;
    private const int OVERSIZED_PREVIEW_BYTES = 1_024;

    public function __construct(
        private int $maxEntries = 500,
        private int $maxRetainedBytes = 262_144,
        private int $maxRecordBytes = 65_536,
    ) {
        if ($maxEntries < 1 || $maxRecordBytes < 1 || $maxRetainedBytes < $maxRecordBytes) {
            throw new \InvalidArgumentException('Limits must be positive, and the retained byte budget must fit one record.');
        }
    }

    public function read(string $path): LogReadResult
    {
        if (!is_file($path) || ($handle = @fopen($path, 'rb')) === false) {
            throw new \RuntimeException('Cannot read log file: ' . $path);
        }

        try {
            $stat = fstat($handle);
            if ($stat === false) {
                throw new \RuntimeException('Cannot determine log file size: ' . $path);
            }
            $remaining = $stat['size'];
            $window = new \SplQueue();
            $retainedBytes = 0;
            $totalEntries = 0;
            $lineNumber = 0;

            // Stop at the original file size even if another process appends records.
            while ($remaining > 0) {
                $line = fgets($handle, min($this->maxRecordBytes + 2, $remaining + 1));
                if ($line === false) {
                    throw new \RuntimeException('Cannot finish reading log file; it may have been truncated: ' . $path);
                }

                ++$lineNumber;
                $bytes = \strlen($line);
                $remaining -= $bytes;
                if ($bytes > $this->maxRecordBytes) {
                    throw new \RuntimeException(\sprintf('Log record on line %d exceeds the %d-byte limit.', $lineNumber, $this->maxRecordBytes));
                }
                if (trim($line) === '') {
                    continue;
                }

                while (!$window->isEmpty() && ($window->count() >= $this->maxEntries || $retainedBytes + $bytes > $this->maxRetainedBytes)) {
                    [, $removedBytes] = $window->dequeue();
                    $retainedBytes -= $removedBytes;
                }

                $window->enqueue([$this->parse($line, $lineNumber), $bytes]);
                $retainedBytes += $bytes;
                ++$totalEntries;
            }

            $entries = [];
            foreach ($window as [$entry]) {
                $entries[] = $entry;
            }

            return new LogReadResult($entries, $totalEntries);
        } finally {
            fclose($handle);
        }
    }

    public function readPage(string $path, ?int $cursor = null, bool $forward = false, string $query = ''): LogReadPage
    {
        $scan = $this->scanPage($path, $cursor, $forward, $query);
        while ($scan->valid()) {
            $scan->next();
        }

        return $scan->getReturn();
    }

    /**
     * Starts at EOF by default, or at the supplied byte boundary.
     * Progress yields let the caller schedule the next bounded block of work.
     *
     * @return \Generator<int, null, void, LogReadPage>
     */
    public function scanPage(string $path, ?int $cursor = null, bool $forward = false, string $query = ''): \Generator
    {
        if (!is_file($path) || ($handle = @fopen($path, 'rb')) === false) {
            throw new \RuntimeException('Cannot read log file: ' . $path);
        }

        try {
            $stat = fstat($handle);
            if ($stat === false) {
                throw new \RuntimeException('Cannot determine log file size: ' . $path);
            }

            $size = $stat['size'];
            $cursor = min($size, max(0, $cursor ?? ($forward ? 0 : $size)));
            // An old EOF cursor can be inside a record after the writer appends.
            $skipPartialRecord = $cursor > 0 && $cursor < $size && $this->readBlock($handle, $cursor - 1, 1) !== "\n";
            $lines = $forward ? $this->linesForward($handle, $cursor, $size) : $this->linesBackward($handle, $cursor);
            $entries = [];
            $retainedBytes = 0;
            $firstOffset = null;
            $lastOffset = null;
            $exhausted = true;

            foreach ($lines as $record) {
                if ($record === null) {
                    yield null;

                    continue;
                }
                if ($skipPartialRecord) {
                    $skipPartialRecord = false;

                    continue;
                }

                [$start, $end, $text] = $record;
                $length = $end - $start;
                $oversized = $length > $this->maxRecordBytes;
                if (!$oversized && trim($text) === '') {
                    continue;
                }

                $entry = $this->parsePageEntry($text, $oversized);
                if ($query !== ''
                    && mb_stripos($text, $query, 0, 'UTF-8') === false
                    && mb_stripos($entry->label() . ' ' . $entry->description(), $query, 0, 'UTF-8') === false
                ) {
                    if (!$oversized || !(yield from $this->longRecordMatches($handle, $start, $end, $query))) {
                        continue;
                    }
                }

                // Count bytes of source data retained. An oversized record retains only a preview.
                $bytes = $oversized ? min($this->maxRecordBytes, self::OVERSIZED_PREVIEW_BYTES) : $length;
                if ($retainedBytes + $bytes > $this->maxRetainedBytes) {
                    $exhausted = false;
                    break;
                }
                $entries[] = $entry;
                $retainedBytes += $bytes;
                $firstOffset = min($firstOffset ?? $start, $start);
                $lastOffset = max($lastOffset ?? $end, $end);

                if (\count($entries) === $this->maxEntries || $retainedBytes === $this->maxRetainedBytes) {
                    $exhausted = false;
                    break;
                }
            }

            return new LogReadPage(
                $forward ? $entries : array_reverse($entries),
                $firstOffset !== null && $firstOffset > 0 && ($forward ? $cursor > 0 : !$exhausted) ? $firstOffset : null,
                $lastOffset !== null && $lastOffset < $size && ($forward ? !$exhausted : $cursor < $size) ? $lastOffset : null,
                $size,
            );
        } finally {
            fclose($handle);
        }
    }

    /**
     * @param resource $handle
     *
     * @return \Generator<int, array{int, int, string}|null, void, void>
     */
    private function linesForward($handle, int $cursor, int $size): \Generator
    {
        $text = '';
        $recordStart = $cursor;

        while ($cursor < $size) {
            $length = min(self::BLOCK_BYTES, $size - $cursor);
            $fragments = explode("\n", $this->readBlock($handle, $cursor, $length));
            $lastFragment = \count($fragments) - 1;

            foreach ($fragments as $index => $fragment) {
                if (\strlen($text) < $this->maxRecordBytes) {
                    $text .= substr($fragment, 0, $this->maxRecordBytes - \strlen($text));
                }
                $cursor += \strlen($fragment);
                if ($index < $lastFragment) {
                    ++$cursor;
                    yield [$recordStart, $cursor, $text];
                    $recordStart = $cursor;
                    $text = '';
                }
            }

            yield null;
        }

        if ($recordStart < $cursor) {
            yield [$recordStart, $cursor, $text];
        }
    }

    /**
     * @param resource $handle
     *
     * @return \Generator<int, array{int, int, string}|null, void, void>
     */
    private function linesBackward($handle, int $cursor): \Generator
    {
        $text = '';
        $recordEnd = $cursor;

        while ($cursor > 0) {
            $length = min(self::BLOCK_BYTES, $cursor);
            $fragments = explode("\n", $this->readBlock($handle, $cursor - $length, $length));
            for ($index = \count($fragments) - 1; $index >= 0; --$index) {
                $fragment = $fragments[$index];
                $cursor -= \strlen($fragment);
                // When scanning backward, keep the beginning of an overlong record.
                $text = substr($fragment . $text, 0, $this->maxRecordBytes);
                if ($index > 0) {
                    if ($cursor < $recordEnd) {
                        yield [$cursor, $recordEnd, $text];
                    }
                    $recordEnd = $cursor;
                    $text = '';
                    --$cursor;
                }
            }

            yield null;
        }

        if ($recordEnd > 0) {
            yield [0, $recordEnd, $text];
        }
    }

    /** @param resource $handle */
    private function readBlock($handle, int $offset, int $length): string
    {
        $block = stream_get_contents($handle, $length, $offset);
        if ($block === false || \strlen($block) !== $length) {
            throw new \RuntimeException('Cannot finish reading log file; it may have been truncated.');
        }

        return $block;
    }

    private function parsePageEntry(string $text, bool $oversized): LogEntry
    {
        if ($oversized) {
            return new LogEntry('', 'LOG', '', '[Truncated log entry] ' . substr($text, 0, self::OVERSIZED_PREVIEW_BYTES), [], []);
        }

        try {
            return $this->parse($text, 0);
        } catch (\RuntimeException) {
            return new LogEntry('', 'LOG', '', rtrim($text, "\r"), [], []);
        }
    }

    /**
     * Search beyond the preview of a giant record without allocating the record.
     *
     * @param resource $handle
     *
     * @return \Generator<int, null, void, bool>
     */
    private function longRecordMatches($handle, int $start, int $end, string $query): \Generator
    {
        // Any matching code point can occupy up to four bytes in UTF-8.
        $overlap = 4 * mb_strlen($query, 'UTF-8') + 3;
        $tail = '';
        while ($start < $end) {
            $length = min(self::BLOCK_BYTES, $end - $start);
            $text = $tail . $this->readBlock($handle, $start, $length);
            if (mb_stripos($text, $query, 0, 'UTF-8') !== false) {
                return true;
            }
            $tail = substr($text, -$overlap);
            $start += $length;
            yield null;
        }

        return false;
    }

    private function parse(string $line, int $lineNumber): LogEntry
    {
        try {
            if (1 !== preg_match('/^\[([^\]\r\n]+)\] ([^\s:]+)\.([A-Z]+): (.*)$/D', rtrim($line, "\r\n"), $parts)) {
                throw new \UnexpectedValueException('Expected a Monolog line record.');
            }

            $timestamp = new \DateTimeImmutable($parts[1]);
            $dateErrors = \DateTimeImmutable::getLastErrors();
            if ($dateErrors !== false && $dateErrors['warning_count'] > 0) {
                throw new \UnexpectedValueException('Invalid log timestamp.');
            }
            $level = Level::fromName($parts[3]);
            $message = $parts[4];
            $extra = $this->extractTrailingData($message);
            $context = $this->extractTrailingData($message);

            return new LogEntry(
                $timestamp->format('Y-m-d\TH:i:s.uP'),
                $level->getName(),
                $parts[2],
                $message,
                $context,
                $extra,
            );
        } catch (\JsonException|\UnexpectedValueException|\DateMalformedStringException|\UnhandledMatchError $exception) {
            throw new \RuntimeException(\sprintf('Invalid Monolog line record on line %d.', $lineNumber), previous: $exception);
        }
    }

    /** @return array<mixed> */
    private function extractTrailingData(string &$text): array
    {
        $depth = 0;
        $inString = false;
        for ($index = \strlen($text) - 1; $index >= 0; --$index) {
            $character = $text[$index];
            if ($character === '"') {
                $backslashes = 0;
                for ($previous = $index - 1; $previous >= 0 && $text[$previous] === '\\'; --$previous) {
                    ++$backslashes;
                }
                if ($backslashes % 2 === 0) {
                    $inString = !$inString;
                }
            }
            if ($inString) {
                continue;
            }
            if ($character === '}' || $character === ']') {
                ++$depth;
            } elseif (($character === '{' || $character === '[') && --$depth === 0) {
                if ($index === 0 || $text[$index - 1] !== ' ') {
                    break;
                }
                $data = json_decode(substr($text, $index), true, 32, \JSON_THROW_ON_ERROR);
                if (!\is_array($data)) {
                    break;
                }
                $text = substr($text, 0, $index - 1);

                return $data;
            }
        }

        throw new \UnexpectedValueException('Expected trailing context and extra data.');
    }
}
