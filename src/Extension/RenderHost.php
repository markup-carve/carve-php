<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use Closure;
use MarkupCarve\Carve\Ast\Node as TypedNode;
use MarkupCarve\Carve\Html\Escape;
use MarkupCarve\Carve\Html\IdPrefix;
use MarkupCarve\Carve\Json\TypedNodeMap;
use MarkupCarve\Carve\Json\TypedTree;
use MarkupCarve\Carve\Node;

/**
 * The host helpers an extension renderer receives (C2-X-033): child lists, plain text, escaping, attributes, generated
 * ids, and the render mode (C2-X-052) with the labels and the profile.
 */
final class RenderHost
{
    /**
     * @param \Closure(array<\MarkupCarve\Carve\Node>, int=): string $blocks Renders blocks at a depth, each indented
     *   as the core writes it there (a raw HTML line keeps its own column).
     * @param \Closure(array<\MarkupCarve\Carve\Node>): string $inlines
     * @param \Closure(array<\MarkupCarve\Carve\Node>): string $plainText
     * @param \Closure(string, bool=): string $nextId Reserve the id unless a renderer tests its own exact ids.
     * @param \Closure(string): bool $idTaken Whether an authored or generated id is already reserved.
     * @param string $profile
     * @param string $groupLabel The `tabsGroup` label (C2-X-047).
     * @param (\Closure(\MarkupCarve\Carve\Node, bool, bool, string|null): string)|null $attributes The authored attributes of a node,
     *   and the generated source line of a block element.
     * @param string $mode `interactive` or `static`.
     * @param array<string, string> $labels
     * @param bool $sourceLines
     * @param int $blockDepth The indentation level of the current block, in two-space units (C2-H-042).
     * @param (\Closure(string): bool)|null $urlAllowed Whether a URL passes the URL policy (C2-H-128).
     * @param bool $stripAuthoredStyle Omit authored CSS while retaining generated styles.
     * @param bool $captioned The host already writes the figure of a claimed captioned fence.
     * @param string $idPrefix
     * @param array<string, string> $texts The source texts by file, for the positions of readonly nodes.
     * @param \MarkupCarve\Carve\Json\TypedNodeMap|null $map
     */
    public function __construct(
        public readonly Closure $blocks,
        public readonly Closure $inlines,
        public readonly Closure $plainText,
        public readonly Closure $nextId,
        public readonly string $profile,
        public readonly string $groupLabel,
        public readonly Closure $idTaken,
        private readonly ?Closure $attributes = null,
        public readonly string $mode = 'interactive',
        public readonly array $labels = [],
        public readonly bool $sourceLines = false,
        public readonly int $blockDepth = 0,
        private readonly ?Closure $urlAllowed = null,
        public readonly bool $stripAuthoredStyle = false,
        public readonly bool $captioned = false,
        public readonly string $idPrefix = '',
        private readonly array $texts = [],
        private readonly ?TypedNodeMap $map = null,
    ) {
    }

    /**
     * @internal The map a renderer that takes readonly nodes reads its node through.
     */
    public function typedMap(): TypedNodeMap
    {
        return new TypedNodeMap($this->texts);
    }

    /**
     * @internal The helpers for a renderer that takes readonly nodes: each node it hands back is the engine node it
     *   came from.
     */
    public function forTyped(TypedNodeMap $map): self
    {
        $helpers = new TypedRenderHelpers($this->blocks, $this->inlines, $this->plainText, $map);

        return new self(
            $helpers->blocks(...),
            $helpers->inlines(...),
            $helpers->plainText(...),
            $this->nextId,
            $this->profile,
            $this->groupLabel,
            $this->idTaken,
            $this->attributes,
            $this->mode,
            $this->labels,
            $this->sourceLines,
            $this->blockDepth,
            $this->urlAllowed,
            $this->stripAuthoredStyle,
            $this->captioned,
            $this->idPrefix,
            $this->texts,
            $map,
        );
    }

    /**
     * @internal The HTML of a renderer for an engine node: a built-in reads the node itself, a host renderer its readonly
     *   form through helpers that hand each node back to the engine.
     */
    public function renderNode(NodeRenderer $renderer, Node $node): string
    {
        if ($renderer instanceof EngineRenderer) {
            return $renderer->renderEngine($node, $this);
        }
        $map = $this->typedMap();

        return $renderer->render($map->typed($node), $this->forTyped($map));
    }

    /**
     * C2-H-128: whether a URL passes the URL policy of the render.
     */
    public function isUrlAllowed(string $url): bool
    {
        return $this->urlAllowed === null || ($this->urlAllowed)($url);
    }

    /**
     * C2-X-033: the attribute string of a node, with a leading space, or empty. `$bare` writes only the generated
     * source line of a block element.
     */
    public function attributes(TypedNode $node, bool $block = true, bool $bare = false, ?string $element = null): string
    {
        $engine = $this->map?->engineNode($node) ?? TypedTree::toInternal($node);

        return $this->attributes === null ? '' : ($this->attributes)($engine, $block, $bare, $element);
    }

    /**
     * @internal `attributes()` for the engine nodes the built-in renderers receive.
     */
    public function engineAttributes(Node $node, bool $block = true, bool $bare = false, ?string $element = null): string
    {
        return $this->attributes === null ? '' : ($this->attributes)($node, $block, $bare, $element);
    }

    public function label(string $key, string $default = ''): string
    {
        return $this->labels[$key] ?? $default;
    }

    public function attribute(string $name, string $value, ?string $element = null): string
    {
        return Escape::attr(IdPrefix::map($this->idPrefix, $name, $value, $element));
    }

    public static function escapeText(string $value): string
    {
        return Escape::text($value);
    }

    public static function escapeAttribute(string $value): string
    {
        return Escape::attr($value);
    }
}
