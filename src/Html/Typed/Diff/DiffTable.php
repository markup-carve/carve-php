<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed\Diff;

/**
 * The parts of a table in its HTML, found by the tree that wrote it.
 *
 * @internal
 */
final readonly class DiffTable
{
    /**
     * @param string $html
     * @param list<\MarkupCarve\Carve\Html\Typed\Diff\DiffTableGroup> $groups
     * @param int $end Where the closing tag of the table starts.
     */
    public function __construct(private string $html, public array $groups, private int $end)
    {
    }

    /**
     * The table with other groups, each as `DiffTableGroup::write()` gives it.
     */
    public function with(string $groups): string
    {
        $head = substr($this->html, 0, $this->groups === [] ? $this->end : $this->groups[0]->from);

        return substr($head, 0, (int)strrpos($head, "\n") + 1) . $groups . substr($this->html, $this->end);
    }
}
