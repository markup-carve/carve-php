<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed\Diff;

/**
 * The heading sections of the after tree around the diff of the document's blocks (C2-H-009): each block is indented
 * by the sections open around it.
 *
 * @internal
 */
final class DiffSections
{
    /**
     * Levels of the open sections, outermost first.
     *
     * @var list<int>
     */
    private array $levels = [];

    /**
     * @var list<string>
     */
    private array $lines = [];

    public function __construct(private readonly DiffMarkup $markup)
    {
    }

    /**
     * Close the sections at `$level` or deeper, then open one with the start tag `$line`.
     */
    public function open(string $line, int $level): void
    {
        while ($this->levels !== [] && end($this->levels) >= $level) {
            array_pop($this->levels);
            $this->lines[] = $this->pad() . '</section>';
        }
        $this->lines[] = $this->pad() . $line;
        $this->levels[] = $level;
    }

    public function add(string $html): void
    {
        $this->lines[] = $this->markup->indent($html, count($this->levels));
    }

    public function close(): string
    {
        while ($this->levels !== []) {
            array_pop($this->levels);
            $this->lines[] = $this->pad() . '</section>';
        }

        return implode("\n", $this->lines);
    }

    private function pad(): string
    {
        return str_repeat('  ', count($this->levels));
    }
}
