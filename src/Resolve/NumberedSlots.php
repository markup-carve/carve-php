<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Resolve;

use function in_array;

/**
 * The order in which resolution visits the slots of an extension node.
 *
 * @internal
 */
final readonly class NumberedSlots
{
    public function __construct(private string $name, private string $version)
    {
    }

    /**
     * C2-H-087: the caption of a list table is the title of its div, so its notes are numbered before those of the rows.
     *
     * @param array<string> $slots The declared order.
     *
     * @return array<string>
     */
    public function order(array $slots): array
    {
        if ($this->name !== 'carve.listTable' || $this->version !== '1' || !in_array('caption', $slots, true)) {
            return $slots;
        }

        return ['caption', ...array_diff($slots, ['caption'])];
    }
}
