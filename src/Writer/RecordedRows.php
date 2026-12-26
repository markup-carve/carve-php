<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Layout\Layout;

/**
 * C2-L-020: the nodes of the supplied tree in which the layout record starts a continuation row.
 *
 * @internal
 */
final class RecordedRows
{
    /**
     * Whether a row starts at the node itself, by the path of the node.
     *
     * @var array<string, bool>|null
     */
    private ?array $starts = null;

    public function __construct(private readonly ?Layout $layout)
    {
    }

    public function startsAt(string $path): bool
    {
        return $this->starts()[$path] ?? false;
    }

    /**
     * Whether a row starts at the node or inside its text.
     */
    public function startsIn(string $path): bool
    {
        return isset($this->starts()[$path]);
    }

    /**
     * @return array<string, bool>
     */
    private function starts(): array
    {
        if ($this->starts === null) {
            $this->starts = [];
            foreach ($this->layout->nodes ?? [] as $entry) {
                foreach ($entry->wraps ?? [] as $wrap) {
                    $this->starts[$wrap->path] = ($this->starts[$wrap->path] ?? false) || $wrap->offset === 0;
                }
            }
        }

        return $this->starts;
    }
}
