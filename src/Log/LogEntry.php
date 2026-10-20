<?php

declare(strict_types=1);

namespace App\Log;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class LogEntry
{
    private const int JSON_FLAGS = \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_INVALID_UTF8_SUBSTITUTE | \JSON_THROW_ON_ERROR;

    /**
     * @param array<mixed> $context
     * @param array<mixed> $extra
     */
    public function __construct(
        public string $timestamp,
        public string $level,
        public string $channel,
        public string $message,
        public array $context,
        public array $extra,
    ) {
    }

    public function label(): string
    {
        return $this->timestamp === '' ? $this->level : substr($this->timestamp, 11, 8) . ' ' . $this->level;
    }

    public function description(): string
    {
        $message = $this->channel === '' ? $this->message : $this->channel . ': ' . $this->message;
        $description = substr(json_encode($message, self::JSON_FLAGS), 1, -1);
        if ($this->context !== []) {
            $description .= ' context=' . json_encode($this->context, self::JSON_FLAGS);
        }
        if ($this->extra !== []) {
            $description .= ' extra=' . json_encode($this->extra, self::JSON_FLAGS);
        }

        // JSON escapes C0 controls, but can leave DEL and Unicode C1 controls intact.
        return preg_replace_callback('/\p{Cc}/u', static fn (array $match): string => \sprintf('\\u%04x', mb_ord($match[0], 'UTF-8')), $description);
    }
}
