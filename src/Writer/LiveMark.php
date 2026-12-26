<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

/**
 * An attribute, raw format or target behind the first `$at` letters of a tree, with `$index` marks before it. A text that
 * spells it has no owner.
 *
 * @internal
 */
final readonly class LiveMark
{
    public function __construct(public int $at, public int $index, public ?LiveConstruct $owner)
    {
    }

    public function moved(int $at): self
    {
        return new self($at, $this->index, $this->owner);
    }
}
