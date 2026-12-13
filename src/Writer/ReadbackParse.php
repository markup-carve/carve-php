<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Block\TypedParse;
use MarkupCarve\Carve\EngineOptions as Options;
use MarkupCarve\Carve\Extension\ExtensionProvider;
use MarkupCarve\Carve\Extension\SlotCopies;
use MarkupCarve\Carve\Layout\Layout;
use MarkupCarve\Carve\LayoutResult;

/**
 * The parse of a source the writer reads back: the typed parse `Carve::parse()` runs, claims included. A claim the
 * typed pass cannot read falls back on the engine parse, which replays the transform calls already made.
 *
 * @internal
 */
final class ReadbackParse
{
    /**
     * @param array<mixed> $extensions The writer's `extensions` option.
     */
    public function __construct(private readonly array $extensions = [])
    {
    }

    public function tree(string $source, bool $positions = false, ?ReadbackScope $scope = null): Document
    {
        return $this->typed()->parse($source, $positions, scope: $scope, findings: false)->tree;
    }

    /**
     * The read-back with its source-layout record (C2-L-001); its tree carries positions.
     */
    public function withLayout(string $source): LayoutResult
    {
        return $this->typed()->withLayout($source);
    }

    /**
     * The source-layout record of the read-back alone. With no extension, whose claim transforms could read them, the
     * parse gives inline texts no positions: the record never reads those.
     */
    public function layout(string $source): Layout
    {
        return $this->typed()->withLayout($source, textPositions: $this->extensions !== [])->layout;
    }

    private function typed(): TypedParse
    {
        // The writer options may hold providers, which the engine's option normalization expands.
        $extensions = [];
        foreach ($this->extensions as $item) {
            if ($item instanceof ExtensionProvider) {
                array_push($extensions, ...array_values($item->definitions()));
            } else {
                $extensions[] = $item;
            }
        }

        // The engine parse gives a claim transform positioned nodes and leaves slot copies unresolved (C2-A-138, C2-X-032).
        return new TypedParse(
            Options::from($extensions === [] ? [] : ['extensions' => $extensions], ['parse', 'resolve']),
            claimPositions: true,
            slotCopies: SlotCopies::Unresolved,
        );
    }
}
