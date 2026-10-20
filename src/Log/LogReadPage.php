<?php

declare(strict_types=1);

namespace App\Log;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class LogReadPage
{
    /** @param list<LogEntry> $entries */
    public function __construct(
        public array $entries,
        public ?int $previousCursor,
        public ?int $nextCursor,
        public int $endOffset,
    ) {
    }
}
