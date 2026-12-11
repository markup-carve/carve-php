<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\ProseMirror;

use MarkupCarve\Carve\Ast\Value\JsonValue;

/**
 * An editor attribute omitted when a ProseMirror document is saved as Carve.
 */
final readonly class IgnoredAttribute
{
    public function __construct(
        public string $path,
        public string $nodeType,
        public string $attribute,
        public JsonValue $value,
    ) {
    }
}
