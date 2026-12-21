<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html;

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

    public function __construct(private readonly string $pad)
    {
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
            return $this->pad . $open . substr($this->lines[0], strlen($this->pad) + 2) . '</blockquote>';
        }

        return $this->pad . $open . "\n" . implode("\n", $this->lines) . "\n" . $this->pad . '</blockquote>';
    }
}
