<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Block;

use MarkupCarve\Carve\Ast\Node\Document;

/**
 * A positioned typed parse with the layout entries as the layout builder gave them, before `LayoutDecoder` reads them.
 *
 * @internal
 *
 * @phpstan-import-type ParserFact from \MarkupCarve\Carve\Layout\SourceFacts
 */
final readonly class LayoutEntries
{
    /**
     * @param \MarkupCarve\Carve\Ast\Node\Document $tree
     * @param array{
     *     version: int,
     *     encoding: string,
     *     source: string,
     *     lineEndings: string,
     *     bom: bool,
     *     nodes: array<int, array<string, ParserFact>>,
     * } $record Each entry holds the fields `LayoutNode::jsonSerialize()` gives, in that order.
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     * @param int $suppressedDiagnostics
     */
    public function __construct(
        public Document $tree,
        public array $record,
        public array $diagnostics,
        public int $suppressedDiagnostics,
    ) {
    }
}
