<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Lint;

/**
 * The bracket stack at a byte: how many brackets are open, and the place of the innermost open note among them.
 *
 * @internal
 */
final readonly class BracketMark
{
    public function __construct(public int $depth, public ?int $note)
    {
    }
}
