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

    private ?string $after = null;

    private ?string $inside = null;

    /**
     * @var (\Closure(): bool)|null
     */
    private ?Closure $single = null;

    public function __construct(private readonly string $pad)
    {
    }

    /**
     * Render in document order. Only an image with a long description needs to know
     * the layout before all children have rendered.
     *
     * @template T of object
     *
     * @param string $open
     * @param int $depth
     * @param array<T> $visible
     * @param \Closure(self, T, int): void $write
     * @param \Closure(T, int): (bool|array<T>) $view
     */
    public function render(string $open, int $depth, array $visible, Closure $write, Closure $view): string
    {
        $this->single = fn (): bool => $this->singleChild($visible, $depth + 1, $view);
        foreach ($visible as $child) {
            $write($this, $child, $depth + 1);
        }
        $this->single = null;

        return $this->layout($open);
    }

    /**
     * An extension without its own wrapper contributes only its fallback. Inspect those
     * blocks at the same depth, with the same profile and attribute rules as their owner.
     *
     * @template T of object
     *
     * @param array<T> $children
     * @param int $depth
     * @param \Closure(T, int): (bool|array<T>) $view
     */
    private function singleChild(array $children, int $depth, Closure $view): bool
    {
        $count = 0;
        $pending = array_reverse($children);
        while ($pending !== []) {
            $child = array_pop($pending);
            $result = $view($child, $depth);
            if (is_array($result)) {
                foreach (array_reverse($result) as $block) {
                    $pending[] = $block;
                }
            } elseif ($result && ++$count > 1) {
                return false;
            }
        }

        return true;
    }

    /**
     * Render in place to preserve callback order. A sibling renderer can still fail and fall back to
     * nothing, so keep the description separate from the paragraph when counting the emitted blocks.
     *
     * @param int $depth
     * @param \Closure(int): ?string $write
     */
    public function describe(int $depth, Closure $write): void
    {
        if ($this->lines === [] && $this->single !== null && ($this->single)()) {
            $this->after = $write($depth - 1);
        } else {
            $this->inside = $write($depth);
        }
    }

    public function append(?string $html, bool $paragraph): void
    {
        if ($html !== null) {
            $this->lines[] = $html;
            $this->paragraph = $paragraph;
        }
        if ($this->inside !== null) {
            $this->lines[] = $this->inside;
            $this->inside = null;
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

    private function layout(string $open): string
    {
        if ($this->paragraph && count($this->lines) === 1) {
            $quote = $this->pad . $open . substr($this->lines[0], strlen($this->pad) + 2) . '</blockquote>';

            return $this->after === null ? $quote : $quote . "\n" . $this->after;
        }

        if ($this->after !== null) {
            array_splice($this->lines, 1, 0, [$this->after]);
        }

        return $this->pad . $open . "\n" . implode("\n", $this->lines) . "\n" . $this->pad . '</blockquote>';
    }
}
