<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use Closure;
use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\FootnoteRef;
use MarkupCarve\Carve\Ast\Node\InlineFootnote;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Ast\Value\Position;
use MarkupCarve\Carve\Html\Typed\Diff\DiffNodeKeys;
use WeakMap;

/**
 * C2-H-215: the roundtrip carriers of the copies an expanded view holds, as the engine's expansion pass leaves them on
 * the nodes it places: the carriers of each copy's element, and the number of the innermost copy around each copied
 * note mark and link.
 *
 * @internal
 */
final class TypedCopyCarriers
{
    /**
     * @var \WeakMap<object, string>
     */
    private WeakMap $holders;

    /**
     * @var \WeakMap<\MarkupCarve\Carve\Ast\Node, int>
     */
    private WeakMap $marks;

    private TypedSnippetCarriers $element;

    public function __construct()
    {
        $this->holders = new WeakMap();
        $this->marks = new WeakMap();
        $this->element = new TypedSnippetCarriers([]);
    }

    /**
     * The element of copy `$n` of `$name` carries its carriers.
     */
    public function hold(InlineContent|Paragraph $holder, int $n, bool $inline, string $name, bool $included): void
    {
        $this->holders[$holder] = ' data-carve-snippet="' . $n . ':' . ($inline ? 'inline' : 'block') . ':$' . $name . '"'
            . ($included ? ' data-carve-snippet-scope="include"' : '');
    }

    /**
     * Gives the note marks and links of copy `$n` its number; those of a copy inside it keep their own.
     *
     * @param array<\MarkupCarve\Carve\Ast\InlineContent> $copy
     * @param int $n
     */
    public function mark(array $copy, int $n): void
    {
        foreach ($copy as $node) {
            if (!$node instanceof Node) {
                continue;
            }
            foreach ((new NodeWalker($node))->walk() as $inside) {
                if ($inside instanceof FootnoteRef || $inside instanceof InlineFootnote || $inside instanceof Link) {
                    $this->marks[$inside] ??= $n;
                }
            }
        }
    }

    /**
     * The HTML of `$node` with the carriers of the copy whose element it is, if any.
     */
    public function on(Node $node, string $html): string
    {
        $carriers = $this->holders[$node] ?? null;

        return $carriers === null ? $html : $this->element->onElement($html, $carriers, $node instanceof Link);
    }

    /**
     * The carrier attributes of a copy's element, or ''.
     */
    public function of(Node $node): string
    {
        return $this->holders[$node] ?? '';
    }

    /**
     * The number of the innermost copy around a note mark or link, or null.
     */
    public function copyOf(Node $node): ?int
    {
        return $this->marks[$node] ?? null;
    }

    /**
     * A view resolved again replaces nodes; each keeps what its original carried.
     */
    public function carry(Node $from, Node $to): void
    {
        if (isset($this->holders[$from])) {
            $this->holders[$to] = $this->holders[$from];
        }
        if (isset($this->marks[$from])) {
            $this->marks[$to] = $this->marks[$from];
        }
    }

    /**
     * The same view read again (from its JSON): each node keeps what the node at its place carried.
     */
    public function along(Node $from, Node $to): void
    {
        $walker = new NodeWalker($from);
        $stack = [[$from, $to]];
        while ($stack !== []) {
            [$f, $t] = array_pop($stack);
            $this->carry($f, $t);
            $fromKids = $walker->children($f);
            $toKids = $walker->children($t);
            if (count($fromKids) !== count($toKids)) {
                continue;
            }
            foreach ($fromKids as $at => $kid) {
                $stack[] = [$kid, $toKids[$at]];
            }
        }
    }

    /**
     * A transform's `with...()` copy of a copy's element keeps its position object, and with it the carriers, as the
     * engine's node map keeps the layout of the node a copy shares its position with (C2-X-054). The closure takes each
     * node of a changed view; null where no element has a position.
     *
     * @return (\Closure(object): void)|null
     */
    public function follower(): ?Closure
    {
        /** @var \WeakMap<\MarkupCarve\Carve\Ast\Value\Position, array<class-string, string>> $held */
        $held = new WeakMap();
        foreach ($this->holders as $node => $carriers) {
            $pos = $this->positionOf($node);
            if ($pos !== null) {
                $held[$pos] = [$node::class => $carriers] + ($held[$pos] ?? []);
            }
        }
        if (count($held) === 0) {
            return null;
        }
        $holders = $this->holders;

        return function (object $node) use ($held, $holders): void {
            $pos = isset($holders[$node]) ? null : $this->positionOf($node);
            $carriers = $pos === null ? null : $held[$pos][$node::class] ?? null;
            if ($carriers !== null) {
                $holders[$node] = $carriers;
            }
        };
    }

    /**
     * A copy made without a position, as one of a claimed extension is, is followed by its place: the node a transform
     * put there carries what the node before it did. A host's transform may put a node of its own there, so under
     * `$host` only a node whose content alone changed is followed.
     */
    public function follow(Node $view, Node $changed, bool $host): void
    {
        $keys = new DiffNodeKeys();
        foreach ((new ChangedNodes($view, $changed))->pairs() as $from => $to) {
            if (isset($this->holders[$to]) || $this->positionOf($from) !== null) {
                continue;
            }
            if (!$host || $keys->sameBesideChildren($from, $to)) {
                $this->carry($from, $to);
            }
        }
    }

    private function positionOf(object $node): ?Position
    {
        $pos = property_exists($node, 'pos') ? $node->pos : null;

        return $pos instanceof Position ? $pos : null;
    }

    public function isEmpty(): bool
    {
        return count($this->holders) === 0;
    }
}
