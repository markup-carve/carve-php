<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use MarkupCarve\Carve\Ast\Generated\SnippetUse;
use MarkupCarve\Carve\Ast\Node;
use WeakMap;

/**
 * The origins of the copies a snippet expansion places in a render view (C2-T-054): each placed node names the use it
 * stands for, as written in the source, and the origin of the copy around that use.
 *
 * @internal
 */
final class TypedViewOrigins
{
    /**
     * The authored use behind each copied use.
     *
     * @var \WeakMap<\MarkupCarve\Carve\Ast\Generated\SnippetUse, \MarkupCarve\Carve\Ast\Generated\SnippetUse>
     */
    private WeakMap $authored;

    /**
     * @var \WeakMap<\MarkupCarve\Carve\Ast\Node, \MarkupCarve\Carve\Html\Typed\TypedViewOrigin>
     */
    private WeakMap $origins;

    /**
     * The origin of the copy being expanded.
     */
    private ?TypedViewOrigin $current = null;

    public function __construct()
    {
        $this->authored = new WeakMap();
        $this->origins = new WeakMap();
    }

    public function copiedUse(SnippetUse $copy, SnippetUse $authored): void
    {
        $this->authored[$copy] = $this->authored[$authored] ?? $authored;
    }

    /**
     * Opens the copy of `$use`: its origin is current until `leave()`.
     *
     * @return \MarkupCarve\Carve\Html\Typed\TypedViewOrigin|null The origin that was current, for `leave()`.
     */
    public function enter(SnippetUse $use): ?TypedViewOrigin
    {
        $outer = $this->current;
        $this->current = new TypedViewOrigin($use->name, ($this->authored[$use] ?? $use)->pos, $outer);

        return $outer;
    }

    /**
     * Closes the copy opened last and returns its origin.
     */
    public function leave(?TypedViewOrigin $outer): ?TypedViewOrigin
    {
        $origin = $this->current;
        $this->current = $outer;

        return $origin;
    }

    /**
     * Marks the nodes placed where a use stood; a use that is written as its spelling keeps the origin it had.
     * Expanding a copy places the nodes of the uses inside it before the copy itself is placed.
     *
     * @param array<\MarkupCarve\Carve\Ast\Node|\MarkupCarve\Carve\Ast\InlineContent> $nodes
     * @param \MarkupCarve\Carve\Html\Typed\TypedViewOrigin|null $origin
     */
    public function place(array $nodes, ?TypedViewOrigin $origin): void
    {
        if ($origin === null) {
            return;
        }
        // A copy whose nodes stand in the list of an outer copy was placed first; the innermost origin stays.
        foreach ($nodes as $node) {
            if ($node instanceof Node) {
                $this->origins[$node] ??= $origin;
            }
        }
    }

    /**
     * A node written in place of `$from` keeps its origin.
     */
    public function carry(Node $from, Node $to): void
    {
        if (isset($this->origins[$from])) {
            $this->origins[$to] = $this->origins[$from];
        }
    }

    public function originOf(Node $node): ?TypedViewOrigin
    {
        return $this->origins[$node] ?? null;
    }
}
