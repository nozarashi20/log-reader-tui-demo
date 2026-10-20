<?php

declare(strict_types=1);

namespace App\Tui;

use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\Tui\Ansi\TextWrapper;
use Symfony\Component\Tui\Input\Key;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Widget\AbstractWidget;
use Symfony\Component\Tui\Widget\FocusableInterface;
use Symfony\Component\Tui\Widget\FocusableTrait;
use Symfony\Component\Tui\Widget\KeybindingsTrait;
use Symfony\Component\Tui\Widget\VerticallyExpandableInterface;

#[Exclude]
final class LogDetailWidget extends AbstractWidget implements FocusableInterface, VerticallyExpandableInterface
{
    use FocusableTrait;
    use KeybindingsTrait;

    private string $text = '';
    private int $offset = 0;
    private int $columns = 0;
    private int $rows = 1;
    private bool $expanded = true;
    /** @var list<string> */
    private array $lines = [];

    protected static function getDefaultKeybindings(): array
    {
        return [
            'up' => [Key::UP],
            'down' => [Key::DOWN],
            'page_up' => [Key::PAGE_UP],
            'page_down' => [Key::PAGE_DOWN],
            'top' => [Key::HOME],
            'bottom' => [Key::END],
        ];
    }

    public function expandVertically(bool $expand): static
    {
        $this->expanded = $expand;
        $this->invalidate();

        return $this;
    }

    public function isVerticallyExpanded(): bool
    {
        return $this->expanded;
    }

    public function setText(string $text): void
    {
        $this->text = $text;
        $this->offset = 0;
        $this->columns = 0;
        $this->lines = [];
        $this->invalidate();
    }

    public function handleInput(string $data): void
    {
        if ($this->onInput !== null && ($this->onInput)($data)) {
            return;
        }
        $keys = $this->getKeybindings();
        $last = max(0, \count($this->lines) - $this->rows);
        $offset = match (true) {
            $keys->matches($data, 'up') => $this->offset - 1,
            $keys->matches($data, 'down') => $this->offset + 1,
            $keys->matches($data, 'page_up') => $this->offset - $this->rows,
            $keys->matches($data, 'page_down') => $this->offset + $this->rows,
            $keys->matches($data, 'top') => 0,
            $keys->matches($data, 'bottom') => $last,
            default => $this->offset,
        };
        $offset = max(0, min($last, $offset));
        if ($offset !== $this->offset) {
            $this->offset = $offset;
            $this->invalidate();
        }
    }

    public function render(RenderContext $context): array
    {
        $columns = max(1, $context->getColumns());
        $this->rows = max(1, $context->getRows());
        if ($this->columns !== $columns) {
            $this->columns = $columns;
            $this->lines = TextWrapper::wrapTextWithAnsi($this->text, $columns);
        }
        $this->offset = min($this->offset, max(0, \count($this->lines) - $this->rows));

        return \array_slice($this->lines, $this->offset, $this->rows);
    }
}
