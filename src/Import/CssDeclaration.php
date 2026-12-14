<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

/**
 * One declaration of a `style` (C2-M-041).
 *
 * @internal
 */
final class CssDeclaration
{
    /**
     * @param string $name The property name, trimmed and in ASCII lower case; empty for a piece without `:`.
     * @param string $value The value, trimmed and without its important mark.
     * @param bool $important
     * @param string $text The piece as written, trimmed.
     */
    public function __construct(
        public readonly string $name,
        public readonly string $value,
        public readonly bool $important,
        public readonly string $text,
    ) {
    }
}
