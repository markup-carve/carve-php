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
     * @param array<string, bool> $sourceNodes The paths of the extensions with a source, and whether a caption is written with it.
     * @param bool $decorative
     */
    public function __construct(
        public array $losses,
        public array $classLosses,
        public array $fallbackNodes,
        public array $sourceNodes,
        public bool $decorative,
    ) {
    }

    public function hasKeyValueLoss(): bool
    {
        foreach ($this->losses as $loss) {
            if (str_ends_with((string)$loss->path, '/1')) {
                return true;
            }
        }

        return false;
    }
}
