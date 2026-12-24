<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

/**
 * Where the rounds of a kind rescue stand in one list: the first child the last round asked at, and the rounds before
 * it that moved forward to it.
 *
 * @internal
 */
final class InlineTrack
{
    public function __construct(public readonly InlineList $list, public readonly int $place, public readonly int $followed)
    {
    }
}
