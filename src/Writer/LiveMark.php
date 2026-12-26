<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

/**
 * An attribute, raw format or target, whose sign stands at `$at` in the letters of a tree. A text that spells it has no
 * owner.
 *
 * @internal
 */
final readonly class LiveMark
{
    public function __construct(public int $at, public ?LiveConstruct $owner)
    {
    }

    public function before(int $letters): self
    {
        return new self($this->at - $letters, $this->owner);
    }
}
