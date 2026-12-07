<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Bbcode;

/**
 * One part of a quote attribution: a `key=value` field, a quoted text or a bare word.
 *
 * @internal
 */
final class AttributionPart
{
    /**
     * @param string|null $key The field name, null for a text.
     * @param string $text The field value or the text.
     * @param bool $quoted
     * @param int $index The position among the parts.
     */
    public function __construct(
        public readonly ?string $key,
        public readonly string $text,
        public readonly bool $quoted,
        public readonly int $index,
    ) {
    }
}
