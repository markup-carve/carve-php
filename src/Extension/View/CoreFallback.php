<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension\View;

use MarkupCarve\Carve\Ast\ChildListRewriter;
use MarkupCarve\Carve\Ast\ChildSlot;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\Div;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\HardBreak;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\Span;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Extension\SemanticSpan;
use MarkupCarve\Carve\Html\AttrValuePolicy;
use MarkupCarve\Carve\Html\Typed\TypedExtensionView;
use function in_array;

/**
 * C2-X-022: the core content a transform puts in a fallback. Each extension node in it becomes the core nodes that render
 * as the node does without a renderer: its fallback, or the span of an unqualified one (C2-A-124), with its attributes.
 *
 * @internal
 */
final readonly class CoreFallback
{
    private ChildListRewriter $rewriter;

    private TypedExtensionView $extensions;

    private ViewEdit $edit;

    public function __construct()
    {
        $this->rewriter = new ChildListRewriter($this->lowered(...));
        $this->extensions = new TypedExtensionView([]);
        $this->edit = new ViewEdit();
    }

    /**
     * The nodes as core content; the same list where it holds no extension node.
     *
     * @template T of \MarkupCarve\Carve\Ast\BlockContent|\MarkupCarve\Carve\Ast\InlineContent
     *
     * @param list<T> $nodes
     * @param class-string<T> $role
     *
     * @return list<T>
     */
    public function of(array $nodes, string $role): array
    {
        return $this->rewriter->list($nodes, ChildSlot::Fallback, $role);
    }

    /**
     * The view with every fallback in it as core content.
     */
    public function document(Document $view): Document
    {
        return (new ChildListRewriter($this->fallbackList(...)))->document($view);
    }

    /**
     * @param list<\MarkupCarve\Carve\Ast\Node> $items
     * @param \MarkupCarve\Carve\Ast\ChildSlot $slot
     *
     * @return list<\MarkupCarve\Carve\Ast\Node>
     */
    private function fallbackList(array $items, ChildSlot $slot): array
    {
        return $slot === ChildSlot::Fallback ? $this->rewriter->list($items, $slot, Node::class) : $items;
    }

    /**
     * @param list<\MarkupCarve\Carve\Ast\Node> $items
     *
     * @return list<\MarkupCarve\Carve\Ast\Node>
     */
    private function lowered(array $items): array
    {
        $out = [];
        foreach ($items as $item) {
            array_push($out, ...match (true) {
                $item instanceof InlineExtension => $this->inline($item),
                $item instanceof BlockExtension => $this->block($item),
                default => [$item],
            });
        }

        // A parent that held content stays with its attributes: a paragraph without visible children is not written.
        return $this->holds($items, InlineExtension::class) && !$this->isVisible($out) ? [...$out, new Text('')] : $out;
    }

    /**
     * @param list<\MarkupCarve\Carve\Ast\Node> $nodes
     * @param class-string<\MarkupCarve\Carve\Ast\Node> $type
     */
    private function holds(array $nodes, string $type): bool
    {
        foreach ($nodes as $node) {
            if ($node instanceof $type) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<\MarkupCarve\Carve\Ast\Node> $nodes
     */
    private function isVisible(array $nodes): bool
    {
        foreach ($nodes as $node) {
            if (!$node instanceof Comment && !$node instanceof SoftBreak && !$node instanceof HardBreak) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<\MarkupCarve\Carve\Ast\Node>
     */
    private function inline(InlineExtension $node): array
    {
        $attrs = $node->attrs;
        if (!str_contains($node->name, '.')) {
            $classes = ['ext-' . $node->name, ...$attrs->classes ?? []];
            $attrs = $attrs === null ? new Attributes(classes: $classes) : $attrs->withClasses($classes);

            return [$this->span($node, $this->edit->nodes($node->children), $attrs)];
        }
        $content = $this->lowered($this->edit->nodes($node->fallback ?? $node->children));

        return $attrs === null && $node->lang === null && $node->dir === null ? $content : [$this->span($node, $content, $attrs)];
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node\InlineExtension $node
     * @param list<\MarkupCarve\Carve\Ast\Node> $content
     * @param \MarkupCarve\Carve\Ast\Value\Attributes|null $attrs
     */
    private function span(InlineExtension $node, array $content, ?Attributes $attrs): Span
    {
        $pairs = $attrs?->keyValues;
        if ($attrs !== null && $pairs !== null) {
            $attrs = $attrs->withKeyValues(array_map($this->plainPair(...), $pairs));
        }

        return new Span($this->edit->inlines($content), attrs: $attrs, pos: $node->pos, dir: $node->dir, lang: $node->lang);
    }

    /**
     * C2-H-075: a span reads a semantic key such as `abbr` as an element. The key is case-sensitive and an HTML attribute
     * name is not, so the uppercase key stays the attribute it is on an extension. A transform does not see the options,
     * so this covers the keys of `SemanticSpan`, which hold the default ones.
     *
     * @param array{0: string, 1: string} $pair
     *
     * @return array{0: string, 1: string}
     */
    private function plainPair(array $pair): array
    {
        $semantic = in_array($pair[0], array_column(SemanticSpan::KEYS, 0), true);

        return $semantic ? [strtoupper($pair[0]), $pair[1]] : $pair;
    }

    /**
     * @return list<\MarkupCarve\Carve\Ast\Node>
     */
    private function block(BlockExtension $node): array
    {
        $fence = $this->extensions->captionedFence($node);
        if ($fence !== null) {
            // C2-X-082: the figure of a claimed fence takes the attributes of the node.
            return [
                $fence->withAttrs($node->attrs)->withPos($node->pos)
                ->withLang($node->lang ?? $fence->lang)->withDir($node->dir ?? $fence->dir),
            ];
        }
        $content = $this->lowered($this->edit->nodes($node->fallback));
        if ($node->lang === null && $node->dir === null && !$this->isWritten($node->attrs)) {
            return $content;
        }

        return [new Div($this->edit->blocks($content), attrs: $node->attrs, pos: $node->pos, dir: $node->dir, lang: $node->lang)];
    }

    /**
     * An event handler, which the renderer drops, leaves no div behind. A reserved key does, because the renderer reports it.
     */
    private function isWritten(?Attributes $attrs): bool
    {
        if ($attrs === null) {
            return false;
        }
        if ($attrs->id !== null || ($attrs->classes ?? []) !== []) {
            return true;
        }
        $policy = new AttrValuePolicy();
        foreach ($attrs->keyValues ?? [] as [$key]) {
            if (!$policy->blockedName(strtolower($key))) {
                return true;
            }
        }

        return false;
    }
}
