<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html;

/**
 * One key as written, from `from` to `to`, with the start of its value and of its attribute block.
 *
 * @internal
 */
final readonly class WrittenAttribute
{
    public function __construct(public int $from, public int $to, public ?int $value, public int $open)
    {
    }
}
