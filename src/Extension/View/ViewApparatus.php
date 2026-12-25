<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension\View;

use Closure;
use MarkupCarve\Carve\Ast\Attributed;
use MarkupCarve\Carve\Ast\BlockContent;
use MarkupCarve\Carve\Ast\ChildListRewriter;
use MarkupCarve\Carve\Ast\ChildSlot;
use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\Directive;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Value\DocumentExtensionsItem;
use MarkupCarve\Carve\Ast\Value\NodeSlots;

/**
 * The reference apparatus edits on readonly views (glossary, index, citations): the walk, the ids a view takes, and
 * the claimed directive with its core fallback (C2-X-022).
 *
 * @internal
 */
final readonly class ViewApparatus
{
    private ViewEdit $edit;

    private ChildListRewriter $withoutIds;

    public function __construct(private CoreFallback $fallback = new CoreFallback())
    {
        $this->edit = new ViewEdit();
        $this->withoutIds = new ChildListRewriter($this->idless(...));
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
            $this->fallback->of($this->edit->copies([$authored]), BlockContent::class),
            '1',
            slots: new NodeSlots(['body' => $body]),
            pos: $authored->pos,
        );
    }

    /**
     * C2-X-022: a copy of the blocks as core content, so it can stand in a qualified fallback.
     *
     * @param list<\MarkupCarve\Carve\Ast\BlockContent> $nodes
     *
     * @return list<\MarkupCarve\Carve\Ast\BlockContent>
     */
    public function coreBlocks(array $nodes): array
    {
        return $this->fallback->of($this->edit->copies($nodes), BlockContent::class);
    }

    /**
     * C2-X-022: a copy of the inlines as core content.
     *
     * @param list<\MarkupCarve\Carve\Ast\InlineContent> $nodes
     *
     * @return list<\MarkupCarve\Carve\Ast\InlineContent>
     */
    public function coreInlines(array $nodes): array
    {
        return $this->fallback->of($this->edit->copies($nodes), InlineContent::class);
    }

    /**
     * Content that is written again elsewhere, without its authored ids: a second node with one fails the transform
     * (C2-X-055).
     *
     * @template T of \MarkupCarve\Carve\Ast\BlockContent|\MarkupCarve\Carve\Ast\InlineContent
     *
     * @param list<T> $nodes
     * @param class-string<T> $role
     *
     * @return list<T>
     */
    public function withoutIds(array $nodes, string $role): array
    {
        return $this->withoutIds->list($nodes, ChildSlot::Children, $role);
    }

    /**
     * @param list<\MarkupCarve\Carve\Ast\Node> $nodes
     *
     * @return list<\MarkupCarve\Carve\Ast\Node>
     */
    private function idless(array $nodes): array
    {
        $out = [];
        foreach ($nodes as $node) {
            $attrs = $node instanceof Attributed ? $node->attributes() : null;
            $out[] = $node instanceof Attributed && $attrs?->id !== null
                ? $node->withAttrs($this->edit->attributes(null, $attrs->classes ?? [], $attrs->keyValues ?? [])) : $node;
        }

        return $out;
    }
}
