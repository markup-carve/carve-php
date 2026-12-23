<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension\View;

use Closure;
use MarkupCarve\Carve\Ast\Attributed;
use MarkupCarve\Carve\Ast\BlockContent;
use MarkupCarve\Carve\Ast\ChildListRewriter;
use MarkupCarve\Carve\Ast\ChildSlot;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\CodeBlock;
use MarkupCarve\Carve\Ast\Node\Directive;
use MarkupCarve\Carve\Ast\Node\Div;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\Span;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Ast\Value\DocumentExtensionsItem;
use MarkupCarve\Carve\Ast\Value\NodeSlots;
use MarkupCarve\Carve\Extension\CoreSpan;
use MarkupCarve\Carve\Html\Typed\TypedExtensionView;

/**
 * The reference apparatus edits on readonly views (glossary, index, citations): the walk, the ids a view takes, and
 * the claimed directive with its core fallback (C2-X-022).
 *
 * @internal
 */
final readonly class ViewApparatus
{
    private ViewEdit $edit;

    public function __construct()
    {
        $this->edit = new ViewEdit();
    }

    /**
     * Visits every node below the view in document order, skipping fallbacks. A visit that returns a node replaces
     * the visited one, and its nodes are not visited; false skips the nodes below it.
     *
     * @param \MarkupCarve\Carve\Ast\Node\Document $view
     * @param \Closure(\MarkupCarve\Carve\Ast\Node): (\MarkupCarve\Carve\Ast\Node|false|null) $visit
     *
     * @return \MarkupCarve\Carve\Ast\Node\Document
     */
    public function walk(Document $view, Closure $visit): Document
    {
        return ViewRewrite::document($view, $visit, false, false);
    }

    /**
     * Every authored id of the view, and the generated heading ids, for generated ids that must not take one.
     */
    public function ids(Document $view): IdPool
    {
        $ids = [];
        $this->walk($view, static function (Node $node) use (&$ids): null {
            $id = $node instanceof Attributed ? $node->attributes()?->id : null;
            if ($id !== null) {
                $ids[$id] = true;
            }
            if ($node instanceof Heading && $node->generatedId !== null) {
                $ids[$node->generatedId] = true;
            }

            return null;
        });

        return new IdPool($ids);
    }

    /**
     * C2-X-054: an inserted node needs its declaration on the root; declarations stay in name order.
     */
    public function declared(Document $view, string $name): Document
    {
        $declared = $view->extensions ?? [];
        foreach ($declared as $entry) {
            if ($entry->name === $name) {
                return $view;
            }
        }
        $declared[] = new DocumentExtensionsItem($name, false, '1', ['body']);
        usort($declared, static fn (DocumentExtensionsItem $a, DocumentExtensionsItem $b): int => strcmp($a->name, $b->name));

        return $view->withExtensions($declared);
    }

    /**
     * A block node that claims a directive: its body is the rewritten directive, its fallback the authored one.
     *
     * @param string $name
     * @param \MarkupCarve\Carve\Ast\Node\Directive $authored
     * @param list<\MarkupCarve\Carve\Ast\Node> $body
     *
     * @return \MarkupCarve\Carve\Ast\Node\BlockExtension
     */
    public function claimDirective(string $name, Directive $authored, array $body): BlockExtension
    {
        return new BlockExtension(
            [],
            $name,
            $this->coreFallback($this->coreBlocks([$authored])),
            '1',
            slots: new NodeSlots(['body' => $body]),
            pos: $authored->pos,
        );
    }

    /**
     * A copy of `$nodes` in which every extension node is its fallback, so it can stand in a qualified fallback.
     *
     * @param list<object> $nodes
     *
     * @return list<\MarkupCarve\Carve\Ast\BlockContent>
     */
    public function coreBlocks(array $nodes): array
    {
        $out = [];
        foreach ($this->edit->nodes($nodes) as $node) {
            if ($node instanceof BlockExtension) {
                array_push($out, ...$this->edit->copies($node->fallback));

                continue;
            }
            if ($node instanceof InlineExtension) {
                array_push($out, ...$this->coreInlines([$node]));

                continue;
            }
            $out[] = ViewRewrite::below($this->edit->copies([$node])[0], $this->core(...), false, false);
        }

        return $this->edit->blocks($out);
    }

    /**
     * C2-X-022: `$blocks` as a fallback, with each extension node at any depth in its core form. Blocks without one are
     * given back as they are.
     *
     * @param list<\MarkupCarve\Carve\Ast\BlockContent> $blocks
     *
     * @return list<\MarkupCarve\Carve\Ast\BlockContent>
     */
    public function coreFallback(array $blocks): array
    {
        return (new ChildListRewriter($this->cores(...)))->list($blocks, ChildSlot::Fallback, BlockContent::class);
    }

    /**
     * @param list<\MarkupCarve\Carve\Ast\Node> $nodes
     *
     * @return list<\MarkupCarve\Carve\Ast\Node>
     */
    private function cores(array $nodes): array
    {
        $out = [];
        foreach ($nodes as $node) {
            if ($node instanceof InlineExtension && !str_contains($node->name, '.')) {
                $out[] = (new CoreSpan())->of($node);

                continue;
            }
            if (!$node instanceof BlockExtension && !$node instanceof InlineExtension) {
                $out[] = $node;

                continue;
            }
            array_push($out, ...$this->carried($node, $this->edit->nodes($this->core($node) ?? [])));
        }

        return $out;
    }

    /**
     * C2-X-035, C2-X-082: the fallback of a node with attributes stands in an element that carries them, a captioned code
     * block carries them itself.
     *
     * @param \MarkupCarve\Carve\Ast\Node\BlockExtension|\MarkupCarve\Carve\Ast\Node\InlineExtension $node
     * @param list<\MarkupCarve\Carve\Ast\Node> $fallback
     *
     * @return list<\MarkupCarve\Carve\Ast\Node>
     */
    private function carried(BlockExtension|InlineExtension $node, array $fallback): array
    {
        if ($node->attrs === null && $node->lang === null && $node->dir === null) {
            return $fallback;
        }
        if ($node instanceof InlineExtension) {
            return [new Span($this->edit->inlines($fallback), $node->attrs, pos: $node->pos, dir: $node->dir, lang: $node->lang)];
        }
        $code = (new TypedExtensionView([]))->captionedFence($node) === null ? null : $fallback[0];
        if ($code instanceof CodeBlock) {
            return [$code->withAttrs($node->attrs)->withLang($node->lang)->withDir($node->dir)];
        }

        return [new Div($this->edit->blocks($fallback), attrs: $node->attrs, pos: $node->pos, dir: $node->dir, lang: $node->lang)];
    }

    /**
     * C2-X-022: core content of the same role; an extension node gives its fallback, or its children as a span.
     *
     * @param list<object> $nodes
     *
     * @return list<\MarkupCarve\Carve\Ast\InlineContent>
     */
    public function coreInlines(array $nodes): array
    {
        $out = [];
        foreach ($this->edit->nodes($nodes) as $node) {
            if ($node instanceof InlineExtension && str_contains($node->name, '.')) {
                array_push($out, ...$this->edit->copies($node->fallback ?? []));

                continue;
            }
            if ($node instanceof InlineExtension) {
                $out[] = new Span($this->coreInlines($node->children), new Attributes(classes: ['ext-' . $node->name]));

                continue;
            }
            $out[] = ViewRewrite::below($this->edit->copies([$node])[0], $this->core(...), false, false);
        }

        return $this->edit->inlines($out);
    }

    /**
     * @return list<object>|null
     */
    private function core(Node $node): ?array
    {
        if ($node instanceof BlockExtension || $node instanceof InlineExtension) {
            return $node instanceof BlockExtension ? $this->coreBlocks([$node]) : $this->coreInlines([$node]);
        }

        return null;
    }
}
