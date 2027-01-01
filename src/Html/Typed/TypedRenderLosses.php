<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use Closure;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Autolink;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\CodeBlock;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Image;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\RawBlock;
use MarkupCarve\Carve\Ast\Node\Xref;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Ast\Value\Position;
use MarkupCarve\Carve\Diagnostics\ByteRange;
use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\DiagnosticCode;
use MarkupCarve\Carve\Diagnostics\IncludeChains;
use MarkupCarve\Carve\Diagnostics\OffsetRange;
use MarkupCarve\Carve\Diagnostics\RecordCode;
use MarkupCarve\Carve\Diagnostics\Severity;
use MarkupCarve\Carve\Diagnostics\TypedNodePaths;
use MarkupCarve\Carve\EngineOptions as Options;
use MarkupCarve\Carve\Html\DeniedRanges;
use MarkupCarve\Carve\Html\RenderLoss;
use MarkupCarve\Carve\Html\RenderLossRange;
use WeakMap;

/**
 * The render-loss entries of a render of readonly nodes (C2-H-132, C2-A-173): each loss with the path, range and
 * file of its node.
 *
 * @internal
 */
final class TypedRenderLosses
{
    /**
     * The extension nodes whose fallback the render wrote, and their positions, which a copy in an expanded view shares.
     *
     * @var \WeakMap<\MarkupCarve\Carve\Ast\Node|\MarkupCarve\Carve\Ast\Value\Position, true>
     */
    private WeakMap $fallbacks;

    /**
     * @param \MarkupCarve\Carve\EngineOptions $o
     * @param list<\MarkupCarve\Carve\Html\RenderLoss> $losses Every loss of the render, those `allowLosses` names included.
     * @param \MarkupCarve\Carve\Ast\Node\Document|null $before The tree before the document transforms, which may
     *   have moved a node out of its include.
     * @param array<string, string> $files The text of each included file, by id.
     */
    public function __construct(
        private readonly Options $o,
        array $losses,
        private readonly ?Document $before = null,
        private readonly array $files = [],
    ) {
        $this->fallbacks = new WeakMap();
        foreach ($losses as $loss) {
            $node = $loss->at;
            if (
                ($node instanceof BlockExtension || $node instanceof InlineExtension) && $node->fallback !== null
                && in_array($loss->code, ['extension-fallback-rendered', 'extension-renderer-failed'], true)
            ) {
                $this->fallbacks[$node] = true;
                if ($node->pos !== null) {
                    $this->fallbacks[$node->pos] = true;
                }
            }
        }
    }

    /**
     * C2-H-130: whether one of the losses of a render makes it throw under `strictLosses`.
     *
     * @param list<\MarkupCarve\Carve\Html\RenderLoss> $losses
     */
    public function fail(array $losses): bool
    {
        return $this->o->strictLosses && $this->counted($losses) !== [];
    }

    /**
     * C2-H-204: the losses `allowLosses` does not name, which alone count for `strictLosses` and `maxLosses`.
     *
     * @param list<\MarkupCarve\Carve\Html\RenderLoss> $losses
     *
     * @return list<\MarkupCarve\Carve\Html\RenderLoss>
     */
    public function counted(array $losses): array
    {
        if ($this->o->allowLosses === []) {
            return $losses;
        }

        return array_values(array_filter($losses, fn (RenderLoss $loss): bool => !isset($this->o->allowLosses[$loss->code])));
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node\Document $doc
     * @param list<\MarkupCarve\Carve\Html\RenderLoss> $losses
     * @param string|null $source The source the node offsets point into; null for a tree without one.
     * @param \MarkupCarve\Carve\Ast\Node\Document|null $authored The tree before expansion, when `$doc`
     *   is an expanded view.
     * @param (\Closure(\MarkupCarve\Carve\Ast\Node, string): bool)|null $skips The slots of `$doc` whose nodes have no
     *   path of their own there.
     *
     * @return list<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    public function diagnostics(Document $doc, array $losses, ?string $source, ?Document $authored = null, ?Closure $skips = null): array
    {
        $targets = [];
        foreach ($losses as $loss) {
            if ($loss->at !== null) {
                $targets[] = $loss->at;
            }
        }
        // A node the expansion kept is located in the authored tree, as the engine locates it; only the nodes it
        // rebuilt are located in the view.
        $paths = $this->writtenPaths($authored ?? $doc, $targets);
        if ($authored !== null) {
            $missing = array_values(array_filter($targets, static fn (Node $node): bool => !isset($paths[$node])));
            foreach ((new TypedNodePaths($skips))->collect($doc, $missing) as $node => $path) {
                $paths[$node] = $path;
            }
        }
        $denied = new DeniedRanges($authored ?? $doc);
        $out = [];
        $ranges = new RenderLossRange();
        $chains = new IncludeChains(...array_values(array_filter([$this->before, $authored, $doc])));
        foreach ($losses as $loss) {
            $node = $loss->at;
            $path = $node === null ? '' : ($paths[$node] ?? null);
            [$start, $end] = $this->range($source, $loss, $ranges, $denied);
            $file = $loss->file ?? $this->position($node)?->file;
            // C2-W-138: on source the path names the node. The clause cases keep the field for a link and an image.
            $isNode = $node instanceof Autolink && ($source !== null || isset($this->files[$file ?? '']));
            if ($path !== null && $loss->field !== null && !$isNode) {
                $path .= '/' . str_replace(['~', '/'], ['~0', '~1'], $loss->field);
            }
            $out[] = new Diagnostic(
                new RecordCode(
                    $loss->code,
                ),
                $this->o->strictLosses ? Severity::Error : Severity::from($loss->severity),
                Channel::RenderLoss,
                $loss->message,
                $path,
                (new OffsetRange())($start, $end),
                $file,
                includedBy: $chains->of($node, $file),
            );
        }

        return $out;
    }

    /**
     * A claimed node holds the same nodes in its `children` and its `fallback`: a loss is located in the one that was
     * written (C2-H-205, C2-X-036).
     *
     * @param \MarkupCarve\Carve\Ast\Node\Document $doc
     * @param list<\MarkupCarve\Carve\Ast\Node> $targets
     *
     * @return \WeakMap<\MarkupCarve\Carve\Ast\Node, string>
     */
    private function writtenPaths(Document $doc, array $targets): WeakMap
    {
        $unwritten = fn (Node $node, string $slot): bool => match ($slot) {
            'children', 'slots' => $this->wroteFallback($node),
            'fallback' => !$this->wroteFallback($node),
            default => false,
        };
        $paths = (new TypedNodePaths($unwritten))->collect($doc, $targets);
        $missing = array_values(array_filter($targets, static fn (Node $node): bool => !isset($paths[$node])));
        if ($missing !== []) {
            foreach ((new TypedNodePaths())->collect($doc, $missing) as $node => $path) {
                $paths[$node] = $path;
            }
        }

        return $paths;
    }

    private function wroteFallback(Node $node): bool
    {
        return ($node instanceof BlockExtension || $node instanceof InlineExtension)
            && (isset($this->fallbacks[$node]) || $node->pos !== null && isset($this->fallbacks[$node->pos]));
    }

    /**
     * The node's range, narrowed to the dropped attribute or the denied destination where the source holds it.
     *
     * @return array{0: int, 1: int}
     */
    private function range(?string $source, RenderLoss $loss, RenderLossRange $ranges, DeniedRanges $denied): array
    {
        $pos = $this->position($loss->at);
        if ($pos === null) {
            return [-1, -1];
        }
        $start = $pos->startOffset;
        $end = $pos->endOffset;
        // C2-N-063: a node of an included file is ranged in that file, by its own position, not by a search of the source.
        if ($source === null) {
            return [$start, $end];
        }
        $text = $pos->file === null ? $source : $this->files[$pos->file] ?? null;

        return match (DiagnosticCode::tryFrom($loss->code)) {
            DiagnosticCode::CarrierAttributeDropped => $text === null
                ? [$start, $end] : $this->droppedRange($text, $loss, $pos, $ranges, $denied),
            DiagnosticCode::DestinationDenied => $text === null
                ? [$start, $end] : $this->deniedRange($text, $loss, $pos, $ranges->in($pos->file), $denied),
            default => [$start, $end],
        };
    }

    /**
     * @param string $source The text of the node's file.
     * @param \MarkupCarve\Carve\Html\RenderLoss $loss
     * @param \MarkupCarve\Carve\Ast\Value\Position $pos
     * @param \MarkupCarve\Carve\Html\RenderLossRange $ranges
     * @param \MarkupCarve\Carve\Html\DeniedRanges $denied
     *
     * @return array{int, int}
     */
    private function deniedRange(string $source, RenderLoss $loss, Position $pos, RenderLossRange $ranges, DeniedRanges $denied): array
    {
        $key = $loss->at instanceof Link || $loss->at instanceof Image ? $loss->at->key : null;
        $used = $this->position($loss->definition);
        $used = $used === null || $used->file !== $pos->file ? null : new ByteRange($used->startOffset, $used->endOffset);
        $range = $denied->locate($source, $key, $loss->slots, $pos->startOffset, $pos->endOffset, $pos->file, $used);
        if ($range !== null) {
            return [$range->startOffset, $range->endOffset];
        }
        // The destination of a reference with no definition in its included file stands in a file further out.
        if (isset($loss->slots['attribute']) || ($pos->file !== null && $key !== null)) {
            return [$pos->startOffset, $pos->endOffset];
        }

        return $this->destinationRange($source, $loss->at, $pos->startOffset, $pos->endOffset, $ranges);
    }

    /**
     * @return array{int, int}
     */
    private function droppedRange(
        string $source,
        RenderLoss $loss,
        Position $pos,
        RenderLossRange $ranges,
        DeniedRanges $denied,
    ): array {
        $node = $loss->at;
        // C2-H-010: a reference takes the attributes it does not have itself from its definition.
        if (
            ($node instanceof Link || $node instanceof Image)
            && $node->key !== null
            && !$this->holds($node->attrs, (string)($loss->slots['key'] ?? ''))
        ) {
            if ($pos->file !== null) {
                // The definition may stand in another file, so the reference is the place.
                return [$pos->startOffset, $pos->endOffset];
            }
            $definition = $denied->definition($node->key);
            if ($definition !== null) {
                return $ranges->droppedRange($source, $loss->slots, $definition->startOffset, $definition->endOffset, [], false);
            }
        }

        return $ranges->droppedRange(
            $source,
            $loss->slots,
            $pos->startOffset,
            $pos->endOffset,
            $this->childPlaces($node, $pos->file),
            $this->literal($node),
        );
    }

    private function holds(?Attributes $attributes, string $name): bool
    {
        foreach ($attributes->keyValues ?? [] as [$key]) {
            if (strcasecmp($key, $name) === 0) {
                return true;
            }
        }

        return false;
    }

    private function literal(?Node $node): bool
    {
        return $node instanceof CodeBlock || $node instanceof RawBlock || $node instanceof BlockExtension;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node|null $node
     * @param string|null $file The file of `$node`, whose offsets the places are in.
     *
     * @return list<array{int, int}>
     */
    private function childPlaces(?Node $node, ?string $file): array
    {
        $places = [];
        $owner = $node instanceof BlockExtension ? $this->position($node)?->endOffset : null;
        foreach ($node === null ? [] : (new NodeWalker($node))->children($node) as $child) {
            $pos = $this->position($child);
            if ($pos === null || $pos->file !== $file) {
                continue;
            }
            // The code block in the fallback of a claimed fence is the node itself.
            if ($child instanceof CodeBlock && $pos->endOffset === $owner) {
                return $this->childPlaces($child, $file);
            }
            $places[] = [$pos->startOffset, $pos->endOffset];
        }

        return $places;
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function destinationRange(string $source, ?Node $node, int $start, int $end, RenderLossRange $ranges): array
    {
        $url = $this->destinationOf($node);
        if ($url === null) {
            return [$start, $end];
        }
        if ((!$node instanceof Link && !$node instanceof Image) || $node->refForm !== null) {
            return $ranges->literalRange($source, $url, $start, $end);
        }
        $children = $node instanceof Link ? $node->children : [];
        $last = $children === [] ? null : $children[array_key_last($children)];
        $labelEnd = $last instanceof Node ? $this->position($last)?->endOffset : null;
        $alt = $node instanceof Image ? $node->alt : null;

        return $ranges->destinationRange($source, $url, $start, $end, $labelEnd, $alt);
    }

    private function destinationOf(?Node $node): ?string
    {
        return match (true) {
            $node instanceof Image => $node->src,
            $node instanceof Link, $node instanceof Autolink, $node instanceof Xref => $node->href,
            default => null,
        };
    }

    private function position(?Node $node): ?Position
    {
        $pos = $node !== null && property_exists($node, 'pos') ? $node->pos : null;

        return $pos instanceof Position ? $pos : null;
    }
}
