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

    /**
     * @var (\Closure(bool): ?string)|null Description blocks of a possible single paragraph, at the final depth.
     */
    private ?Closure $descriptions = null;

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
     * C2-H-080: in the compact form the enclosing block is the quote itself.
     *
     * @param string|null $html
     * @param \Closure(bool): ?string $descriptions
     */
    public function described(?string $html, Closure $descriptions): void
    {
        if ($html !== null && $this->lines === []) {
            $this->descriptions = $descriptions;
            $this->append($html, true);

            return;
        }
        $this->append($html, true);
        $this->append($descriptions(false), false);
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
            $extra = $this->descriptions !== null ? ($this->descriptions)(true) : null;

            return $extra === null ? $quote : $quote . "\n" . $extra;
        }
        if ($this->descriptions !== null) {
            $extra = ($this->descriptions)(false);
            if ($extra !== null) {
                $this->lines[0] .= "\n" . $extra;
            }
        }

        return $this->pad . $open . "\n" . implode("\n", $this->lines) . "\n" . $this->pad . '</blockquote>';
    }
}
