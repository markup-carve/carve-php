<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Block\TypedParse;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Extension\ClaimReplay;
use MarkupCarve\Carve\Extension\ExtensionProvider;
use MarkupCarve\Carve\Extension\SlotCopies;
use MarkupCarve\Carve\Extension\TypedClaimFallback;
use MarkupCarve\Carve\Json\TypedTree;
use MarkupCarve\Carve\Layout\LayoutDecoder;
use MarkupCarve\Carve\LayoutResult;
use MarkupCarve\Carve\Options;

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
        $parse = $this->typed();
        $replay = null;
        if ($parse->takes($source) || $parse->takesClaimed($source)) {
            try {
                return $parse->parse($source, $positions, scope: $scope)->tree;
            } catch (TypedClaimFallback $fallback) {
                $replay = $fallback->replay;
            }
        }
        $options = ['extensions' => $this->extensions];
        ClaimReplay::$pending = $replay;
        try {
            $parsed = $scope === null ? Engine::parse($source, $options, $positions) : Engine::parseInScope($source, $options, $scope);
        } finally {
            ClaimReplay::$pending = null;
        }

        return TypedTree::fromInternal($parsed, $positions || $scope !== null ? $source : null);
    }

    /**
     * The read-back with its source-layout record (C2-L-001); its tree carries positions.
     */
    public function withLayout(string $source): LayoutResult
    {
        $parse = $this->typed();
        $replay = null;
        if ($parse->takesLayout($source) || $parse->takesClaimed($source)) {
            try {
                return $parse->withLayout($source);
            } catch (TypedClaimFallback $fallback) {
                $replay = $fallback->replay;
            }
        }
        ClaimReplay::$pending = $replay;
        try {
            $parsed = Engine::parseWithLayout($source, ['extensions' => $this->extensions]);
        } finally {
            ClaimReplay::$pending = null;
        }

        return new LayoutResult(
            TypedTree::fromInternal($parsed->tree, $source),
            (new LayoutDecoder())->layout($parsed->layout),
            $parsed->diagnostics,
            $parsed->suppressedDiagnostics,
        );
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
