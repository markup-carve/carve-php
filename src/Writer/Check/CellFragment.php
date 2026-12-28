<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

/**
 * The part of a table cell written on one line.
 *
 * @internal
 */
final class CellFragment
{
    /**
     * @var list<\MarkupCarve\Carve\Writer\Check\BacktickRun>
     */
    public array $runs = [];

    /**
     * @param bool $broken Whether a hard break stands before it, so that it starts a line of its own.
     */
    public function __construct(public readonly bool $broken)
    {
    }
}
