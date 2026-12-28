<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Json;

/**
 * A container `DeepJson` has open, or the text around them all.
 *
 * @internal
 */
final class DeepJsonContainer
{
    /**
     * Its text up to `$from`, with the strings put in for its deep members.
     */
    public string $text = '';

    /**
     * The offset the rest of its text is taken from.
     */
    public int $from;

    /**
     * @param int $start
     * @param int $levels The levels it holds, its own included.
     */
    public function __construct(public readonly int $start, public int $levels = 0)
    {
        $this->from = $start;
    }
}
