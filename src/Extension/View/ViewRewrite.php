<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension\View;

use Closure;
use LogicException;
use MarkupCarve\Carve\Ast\ChildListRewriter;
use MarkupCarve\Carve\Ast\ChildSlot;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\IncludeNode;
use MarkupCarve\Carve\Ast\Node\Span;

/**
 * A pre-order rewrite of every child list below a readonly view: each node is offered to the replacement before the
 * nodes below it and after the nodes before it, as a reader meets them. Metadata is not visited; fallbacks only when
 * asked for.
 *
 * @internal
 */
final class ViewRewrite
{
    /**
     * @var list<\MarkupCarve\Carve\Ast\ChildSlot>
     */
    private const METADATA = [
        ChildSlot::MetadataTitle,
        ChildSlot::MetadataSubtitle,
        ChildSlot::MetadataBibliographyTitle,
        ChildSlot::MetadataBibliographyContainerTitle,
        ChildSlot::MetadataHeadersChildren,
        ChildSlot::MetadataFootersChildren,
        ChildSlot::MetadataAbstract,
        ChildSlot::MetadataFields,
    ];

    private ChildListRewriter $rewriter;

    /**
     * How many nodes the walk is inside: 0 for the children of the root. An include counts as none, since its blocks
     * stand in its place (C2-N-075).
     */
    private int $depth = 0;

    /**
     * @param \Closure(\MarkupCarve\Carve\Ast\Node, int, self): (\MarkupCarve\Carve\Ast\Node|list<object>|false|null) $replace
     *   Given the node, its depth and the walk (for `descend()`). Null keeps the node and visits the nodes below it,
     *   false keeps it without visiting them; a node or a list replaces it.
     * @param bool $fallbacks Visits the fallbacks of extension nodes.
     * @param bool $visitReplacements Visits the nodes below a replacement.
     * @param (\Closure(\MarkupCarve\Carve\Ast\Node): bool)|null $enter Whether the nodes below a kept node are
     *   visited; null visits all.
     * @param array<string, list<string>> $slotOrder Declared slot names per extension name.
     */
    private function __construct(
        private readonly Closure $replace,
        bool $fallbacks,
        private readonly bool $visitReplacements,
        private readonly ?Closure $enter,
        array $slotOrder,
    ) {
        $skip = $fallbacks ? self::METADATA : [...self::METADATA, ChildSlot::Fallback];
        $this->rewriter = new ChildListRewriter($this->edit(...), $skip, $slotOrder, static fn (): bool => false);
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node\Document $view
     * @param \Closure(\MarkupCarve\Carve\Ast\Node, int, self): (\MarkupCarve\Carve\Ast\Node|list<object>|false|null) $replace
     * @param bool $fallbacks
     * @param bool $visitReplacements
     * @param (\Closure(\MarkupCarve\Carve\Ast\Node): bool)|null $enter
     *
     * @return \MarkupCarve\Carve\Ast\Node\Document
     */
    public static function document(
        Document $view,
        Closure $replace,
        bool $fallbacks,
        bool $visitReplacements = true,
        ?Closure $enter = null,
    ): Document {
        $order = [];
        foreach ($view->extensions ?? [] as $extension) {
            $order[$extension->name] = $extension->slots;
        }

        return (new self($replace, $fallbacks, $visitReplacements, $enter, $order))->rewriter->document($view);
    }

    /**
     * The lists below one node rewritten; the node itself when nothing changed.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param \Closure(\MarkupCarve\Carve\Ast\Node): (list<object>|null) $replace
     * @param bool $fallbacks
     * @param bool $visitReplacements
     *
     * @return \MarkupCarve\Carve\Ast\Node
     */
    public static function below(Node $node, Closure $replace, bool $fallbacks, bool $visitReplacements = true): Node
    {
        return (new self($replace, $fallbacks, $visitReplacements, null, []))->rewriter->rewrite($node);
    }

    /**
     * Inlines with the lists below them rewritten, fallbacks included.
     *
     * @param list<\MarkupCarve\Carve\Ast\InlineContent> $inlines
     * @param \Closure(\MarkupCarve\Carve\Ast\Node): (list<object>|null) $replace
     * @param bool $visitReplacements
     *
     * @throws \LogicException
     *
     * @return list<\MarkupCarve\Carve\Ast\InlineContent>
     */
    public static function inlines(array $inlines, Closure $replace, bool $visitReplacements = true): array
    {
        $holder = self::below(new Span($inlines), $replace, true, $visitReplacements);

        return $holder instanceof Span ? $holder->children : throw new LogicException('An inline holder changed its kind');
    }

    /**
     * Calls `$visit` on every node below the view in document order.
     *
     * @param \MarkupCarve\Carve\Ast\Node\Document $view
     * @param \Closure(\MarkupCarve\Carve\Ast\Node): void $visit
     * @param bool $fallbacks
     *
     * @return void
     */
    public static function visit(Document $view, Closure $visit, bool $fallbacks): void
    {
        self::document($view, static function (Node $node) use ($visit): ?array {
            $visit($node);

            return null;
        }, $fallbacks);
    }

    /**
     * @param list<\MarkupCarve\Carve\Ast\Node> $items
     *
     * @throws \LogicException
     *
     * @return list<\MarkupCarve\Carve\Ast\Node>
     */
    private function edit(array $items): array
    {
        $out = [];
        foreach ($items as $item) {
            $replaced = ($this->replace)($item, $this->depth, $this);
            if ($replaced === false) {
                $out[] = $item;

                continue;
            }
            if ($replaced instanceof Node) {
                $replaced = [$replaced];
            }
            if ($replaced === null) {
                $out[] = $this->enter === null || ($this->enter)($item) ? $this->descend($item) : $item;

                continue;
            }
            foreach ($replaced as $node) {
                if (!$node instanceof Node) {
                    throw new LogicException('A replacement holds a value that is not a node');
                }
                $out[] = $this->visitReplacements ? $this->descend($node) : $node;
            }
        }

        return $out;
    }

    /**
     * The lists below a node rewritten by this walk, one level deeper than the node unless it is an include.
     */
    public function descend(Node $node): Node
    {
        $level = $node instanceof IncludeNode ? 0 : 1;
        $this->depth += $level;
        try {
            return $this->rewriter->rewrite($node);
        } finally {
            $this->depth -= $level;
        }
    }
}
