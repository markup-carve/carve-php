<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Bbcode;

/**
 * A quote attribution field the caption leaves out: a named field, or text beside a `name=` field.
 *
 * @internal
 */
final class DroppedField
{
    public function __construct(
        public readonly string $field,
        public readonly bool $unnamed,
        public readonly int $index,
    ) {
    }
}
