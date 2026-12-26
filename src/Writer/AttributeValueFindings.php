<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

/**
 * What a write finds in the attributes of its tree before it spells them (C2-W-011): the fields and values it
 * changes, the nodes with a fallback, and whether a decorative image is in it.
 *
 * @internal
 */
final readonly class AttributeValueFindings
{
    /**
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $losses
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $classLosses The losses of classes that stay as they are.
     * @param array<string, true> $fallbackNodes The paths of the nodes with a fallback.
     * @param bool $decorative
     */
    public function __construct(
        public array $losses,
        public array $classLosses,
        public array $fallbackNodes,
        public bool $decorative,
    ) {
    }
}
