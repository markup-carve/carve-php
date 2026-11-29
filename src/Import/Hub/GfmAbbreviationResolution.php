<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Json\TreeEncoder;
use MarkupCarve\Carve\Writer\Writer;

final class GfmAbbreviationResolution
{
    /**
     * @param array<mixed> $children
     *
     * @return array<mixed>
     */
    public static function resolve(array $children): array
    {
        $document = ['type' => 'document', 'astVersion' => '2.0', 'children' => $children];
        $written = Writer::writeWithDiagnostics($document, readsSupplied: false);
        if ($written->diagnostics !== []) {
            return $children;
        }
        $parsed = (new TreeEncoder())->encode(Carve::parse($written->source), null);

        return is_array($parsed['children'] ?? null) ? $parsed['children'] : $children;
    }
}
