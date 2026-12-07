<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\ReversiblePatch;

use stdClass;

/**
 * An unmatched sibling with what edit pairing compares: its structure without scalars and its text.
 *
 * @internal
 */
final readonly class Sibling
{
    public string $shape;

    public string $content;

    public ?string $type;

    /**
     * @param \stdClass|array<mixed>|string|float|int|bool|null $value
     * @param int $index
     */
    public function __construct(public stdClass|array|string|float|int|bool|null $value, public int $index)
    {
        $this->shape = SummaryValues::signature(SummaryValues::structure($value));
        $this->content = SummaryValues::textContent($value);
        $type = $value instanceof stdClass ? ($value->type ?? null) : null;
        $this->type = is_string($type) ? $type : null;
    }
}
