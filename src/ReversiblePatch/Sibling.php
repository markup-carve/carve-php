<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\ReversiblePatch;

use stdClass;

/**
 * An unmatched sibling with what edit pairing compares: its structure without scalars and its text.
 *
 * @phpstan-import-type Json from \MarkupCarve\Carve\Merge\JsonValue
 *
 * @internal
 */
final readonly class Sibling
{
    public string $shape;

    public string $content;

    public ?string $type;

    /**
     * @param \stdClass|array<array-key, Json>|string|float|int|bool|null $value
     * @param int $index
     * @param \MarkupCarve\Carve\ReversiblePatch\SummaryValues $values
     */
    public function __construct(
        public stdClass|array|string|float|int|bool|null $value,
        public int $index,
        SummaryValues $values,
    ) {
        $this->shape = $values->signature($values->structure($value));
        $this->content = $values->textContent($value);
        $type = $value instanceof stdClass ? ($value->type ?? null) : null;
        $this->type = is_string($type) ? $type : null;
    }
}
