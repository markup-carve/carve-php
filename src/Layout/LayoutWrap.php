<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Layout;

use JsonSerializable;

/**
 * Where an authored line break wraps a node's text (C2-L-047): the 1-based line, the child path and the byte offset
 * in the child, and for a table cell its row and column.
 */
final readonly class LayoutWrap implements JsonSerializable
{
    public function __construct(
        public int $line,
        public string $path,
        public int $offset,
        public ?int $row = null,
        public ?int $col = null,
    ) {
    }

    /**
     * The same wrap in another child, that many bytes further.
     */
    public function at(string $path, int $behind = 0): self
    {
        return new self($this->line, $path, $this->offset + $behind, $this->row, $this->col);
    }

    /**
     * @return array<string, string|int>
     */
    public function jsonSerialize(): array
    {
        $out = ['line' => $this->line, 'path' => $this->path, 'offset' => $this->offset];
        if ($this->row !== null) {
            $out['row'] = $this->row;
        }
        if ($this->col !== null) {
            $out['col'] = $this->col;
        }

        return $out;
    }
}
