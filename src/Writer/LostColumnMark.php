<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

/**
 * A `<` mark that the source of a table row lost.
 *
 * @internal
 */
final readonly class LostColumnMark
{
    /**
     * @param int $cell The place among the supplied cells of the row of the cell that has the mark.
     * @param int|null $mark That of the mark itself, null for one that only the count of the cell gives.
     */
    public function __construct(public int $cell, public ?int $mark)
    {
    }

    /**
     * The place of the cell that a report names.
     */
    public function place(): int
    {
        return $this->mark ?? $this->cell;
    }

    /**
     * The field of that cell.
     */
    public function field(): string
    {
        return $this->mark === null ? 'colspan' : 'span';
    }
}
