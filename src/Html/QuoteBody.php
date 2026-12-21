<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html;

use Closure;

/**
 * C2-H-006: choose the layout after each child has produced zero, one or several visible blocks.
 *
 * @internal
 */
final class QuoteBody
{
    /**
     * @var list<string>
     */
    private array $lines = [];

    private bool $paragraph = false;

    public ?string $after = null;

    /**
     * @param string $pad
     * @param \Closure(): bool $single Check siblings only when a description needs its depth.
     */
    public function __construct(private readonly string $pad, private readonly Closure $single)
    {
    }

    public function compact(): bool
    {
        return $this->lines === [] && ($this->single)();
    }

    public function append(?string $html, bool $paragraph): void
    {
        if ($html !== null) {
            $this->lines[] = $html;
            $this->paragraph = $paragraph;
        }
    }

    /**
     * @param array<string> $texts
     */
    public function degraded(array $texts): void
    {
        foreach ($texts as $text) {
            $this->append($this->pad . '  <p>' . $text . '</p>', true);
        }
    }

    public function render(string $open): string
    {
        if ($this->paragraph && count($this->lines) === 1) {
            $quote = $this->pad . $open . substr($this->lines[0], strlen($this->pad) + 2) . '</blockquote>';

            return $this->after === null ? $quote : $quote . "\n" . $this->after;
        }

        return $this->pad . $open . "\n" . implode("\n", $this->lines) . "\n" . $this->pad . '</blockquote>';
    }
}
