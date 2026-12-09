<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Block\TypedParse;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Extension\ClaimReplay;
use MarkupCarve\Carve\Extension\SlotCopies;
use MarkupCarve\Carve\Extension\TypedClaimFallback;
use MarkupCarve\Carve\Json\TypedTree;
use MarkupCarve\Carve\Layout\LayoutDecoder;
use MarkupCarve\Carve\LayoutResult;
use MarkupCarve\Carve\Options;

/**
 * The parse of a source the writer reads back: the typed parse `Carve::parse()` runs. With extensions registered, a
 * claim the typed claim pass does not read takes the engine parse, as it does for `Carve::parse()`.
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
        if ($this->extensions === [] || $parse->takes($source) || $parse->takesClaimed($source)) {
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
        if ($parse->takesLayout($source)) {
            return $parse->withLayout($source);
        }
        $parsed = Engine::parseWithLayout($source, ['extensions' => $this->extensions]);

        return new LayoutResult(
            TypedTree::fromInternal($parsed->tree, $source),
            (new LayoutDecoder())->layout($parsed->layout),
            $parsed->diagnostics,
            $parsed->suppressedDiagnostics,
        );
    }

    private function typed(): TypedParse
    {
        if ($this->extensions === []) {
            return new TypedParse(Options::from([], ['parse', 'resolve']));
        }

        // A claim transform reads positions even where the read-back drops them, as on the engine parse.
        return new TypedParse(
            Options::from(['extensions' => $this->extensions], ['parse', 'resolve']),
            claimPositions: true,
            slotCopies: SlotCopies::Refused,
        );
    }
}
