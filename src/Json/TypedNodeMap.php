<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Json;

use MarkupCarve\Carve\Ast\Node as TypedNode;
use MarkupCarve\Carve\Ast\Value\NodeSlots;
use MarkupCarve\Carve\Ast\Value\Position;
use MarkupCarve\Carve\Extension\Extensions;
use MarkupCarve\Carve\Html\Typed\EditedCopies;
use MarkupCarve\Carve\Node;
use SplObjectStorage;
use WeakMap;
use function count;
use function is_array;
use function is_int;

/**
 * The readonly form of an engine subtree for a host callback, and the way back: each readonly node maps to the engine
 * node it was read from, so a host helper that renders it, or a result that keeps it, works on the engine's own node
 * with its positions, layout and resolved facts.
 *
 * @internal
 */
final class TypedNodeMap
{
    /**
     * The members of a packed position, in the order `TreeDecoder` packs them.
     *
     * @var array<string>
     */
    private const POS_KEYS = ['endColumn', 'endLine', 'endOffset', 'startColumn', 'startLine', 'startOffset'];

    /**
     * The layout facts of an element or a note mark of a snippet copy.
     *
     * @var array<string>
     */
    private const CARRIED = ['snippetCarrier', 'snippetMark', 'snippetWrapper'];

    /**
     * @var \SplObjectStorage<\MarkupCarve\Carve\Ast\Node, \MarkupCarve\Carve\Node>
     */
    private SplObjectStorage $engine;

    /**
     * @var \SplObjectStorage<\MarkupCarve\Carve\Node, true> Engine nodes a result already holds once.
     */
    private SplObjectStorage $placed;

    /**
     * @var \SplObjectStorage<\MarkupCarve\Carve\Ast\Value\Position, \MarkupCarve\Carve\Node> The engine node of each
     *   position a paired node holds; a `with...()` copy keeps the position object.
     */
    private SplObjectStorage $positions;

    /**
     * @var \SplObjectStorage<\MarkupCarve\Carve\Ast\Node, \MarkupCarve\Carve\Node> The engine node each edited node of a
     *   snippet copy was made from.
     */
    private SplObjectStorage $edited;

    /**
     * Whether a paired node is part of a snippet copy that carries something.
     */
    private bool $carries = false;

    /**
     * @param array<string, string> $sources File to text (`''` the main source), for the positions of the readonly
     *   nodes; empty for none.
     * @param bool $copies A result gets a copy of every engine node it keeps, as the fallback of a claim (C2-X-016).
     * @param \MarkupCarve\Carve\Json\TreeEncoder|null $encoder Shared by the maps of one render, so each text's line
     *   starts are read once.
     * @param \WeakMap<\MarkupCarve\Carve\Ast\Node, \MarkupCarve\Carve\Node>|null $seen Shared by the maps of one render: the
     *   engine node of each readonly node, so a node that a renderer keeps from an earlier call stays the same node.
     */
    public function __construct(
        private readonly array $sources = [],
        private readonly bool $copies = false,
        private ?TreeEncoder $encoder = null,
        private readonly ?WeakMap $seen = null,
    ) {
        $this->engine = new SplObjectStorage();
        $this->placed = new SplObjectStorage();
        $this->positions = new SplObjectStorage();
        $this->edited = new SplObjectStorage();
    }

    /**
     * C2-H-215: what a node of a snippet copy carries goes on with the node a transform made of it.
     */
    public function followCopies(TypedNode $view, TypedNode $changed): void
    {
        if (!$this->carries) {
            return;
        }
        $carries = fn (TypedNode $node): bool => $this->hasCarried($this->mapped($node));
        foreach ((new EditedCopies($view, $changed))->pairs($carries) as $from => $to) {
            $this->edited[$to] = $this->engine[$from];
        }
    }

    private function hasCarried(?Node $node): bool
    {
        foreach (self::CARRIED as $key) {
            if (isset($node->layout[$key])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Pairs a readonly tree of the same shape as `$node` with it, as `typed()` pairs the tree it builds.
     */
    public function adopt(TypedNode $typed, Node $node): void
    {
        $this->pair($typed, $node);
    }

    public function typed(Node $node): TypedNode
    {
        $this->encoder ??= new TreeEncoder();
        $typed = TypedTree::fromEncoded($this->encoder->subtree($node, $this->sources));
        $this->pair($typed, $node);

        return $typed;
    }

    /**
     * The engine node of a readonly node, for a host helper that only reads it; one the host built itself is converted.
     */
    public function engineNode(TypedNode|Node $node): Node
    {
        if ($node instanceof Node) {
            return $node;
        }

        return $this->engine->offsetExists($node) ? $this->engine[$node] : $this->convert($node, false);
    }

    /**
     * The engine node a readonly node came from, or null for one the host built itself.
     */
    public function mapped(TypedNode $node): ?Node
    {
        return $this->engine->offsetExists($node) ? $this->engine[$node] : null;
    }

    /**
     * The engine node of the parsed node a copy (`withAttrs()` and the like) shares its position with.
     */
    public function origin(TypedNode $node): ?Node
    {
        $pos = property_exists($node, 'pos') ? $node->pos : null;

        return $pos instanceof Position && $this->positions->offsetExists($pos) ? $this->positions[$pos] : null;
    }

    /**
     * @param array<\MarkupCarve\Carve\Ast\Node|\MarkupCarve\Carve\Node> $nodes
     *
     * @return array<\MarkupCarve\Carve\Node>
     */
    public function engineNodes(array $nodes): array
    {
        return array_map($this->engineNode(...), array_values($nodes));
    }

    /**
     * The engine tree of a readonly tree a callback returns: every node it kept from the tree it was handed is the
     * engine node it came from (a copy where the result holds it more than once), the rest is converted.
     */
    public function engineOf(TypedNode $node): Node
    {
        return $this->convert($node, true);
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param bool $place The result enters the tree, so an engine node it holds twice is copied the second time.
     */
    private function convert(TypedNode $node, bool $place): Node
    {
        $kept = $this->kept($node, $place);
        if ($kept !== null) {
            return $kept;
        }
        $engine = TypedTree::toInternal($node);
        $this->graft($node, $engine, $place);

        return $engine;
    }

    private function kept(TypedNode $node, bool $place): ?Node
    {
        if (!$this->engine->offsetExists($node)) {
            return $place ? null : $this->seen[$node] ?? null;
        }
        $engine = $this->engine[$node];
        if (!$place) {
            return $engine;
        }
        if ($this->copies || $this->placed->offsetExists($engine)) {
            return Extensions::copy($engine);
        }
        $this->placed[$engine] = true;

        return $engine;
    }

    /**
     * Put the kept engine nodes into the converted engine form of a readonly node, which has the same shape.
     *
     * @param \MarkupCarve\Carve\Ast\Node $typed
     * @param \MarkupCarve\Carve\Node $engine
     * @param bool $place
     */
    private function graft(TypedNode $typed, Node $engine, bool $place): void
    {
        if ($this->seen !== null && !$place) {
            $this->seen[$typed] = $engine;
        }
        $this->packPosition($engine);
        $this->keepFacts($typed, $engine);
        foreach (get_object_vars($typed) as $field => $value) {
            if ($field === 'children' && is_array($value) && $engine->children !== null) {
                $children = $engine->children;
                $this->graftList($value, $children, $place);
                $engine->children = $children;
            } elseif ($value instanceof TypedNode && ($engine->f[$field] ?? null) instanceof Node) {
                $kept = $this->kept($value, $place);
                if ($kept !== null) {
                    $engine->f[$field] = $kept;
                } else {
                    $this->graft($value, $engine->f[$field], $place);
                }
            } elseif ($value instanceof NodeSlots && is_array($engine->f['slots'] ?? null)) {
                $slots = $engine->f['slots'];
                foreach ($value->items as $name => $list) {
                    if (is_array($slots[$name] ?? null)) {
                        $this->graftList($list, $slots[$name], $place);
                    }
                }
                $engine->f['slots'] = $slots;
            } elseif (is_array($value) && is_array($engine->f[$field] ?? null)) {
                $list = $engine->f[$field];
                $this->graftList($value, $list, $place);
                $engine->f[$field] = $list;
            }
        }
    }

    /**
     * @param-out array<T|\MarkupCarve\Carve\Node> $engine
     *
     * @template T
     *
     * @param array<mixed> $typed
     * @param array<T> $engine
     * @param bool $place
     */
    private function graftList(array $typed, array &$engine, bool $place): void
    {
        foreach ($typed as $at => $item) {
            if (!$item instanceof TypedNode || !($engine[$at] ?? null) instanceof Node) {
                continue;
            }
            $kept = $this->kept($item, $place);
            if ($kept !== null) {
                $engine[$at] = $kept;
            } else {
                $this->graft($item, $engine[$at], $place);
            }
        }
    }

    /**
     * A readonly position converts in constructor order, which the decoder keeps as a layout fact; the engine's own
     * nodes hold it packed, and a layout record would write it as a member of the node's entry.
     */
    private function packPosition(Node $engine): void
    {
        $pos = $engine->layout['pos'] ?? null;
        if (!is_array($pos) || $engine->treePos !== '') {
            return;
        }
        $packed = [];
        foreach (self::POS_KEYS as $key) {
            if (!is_int($pos[$key] ?? null)) {
                return;
            }
            $packed[] = $pos[$key];
        }
        if (count($pos) !== count($packed)) {
            return;
        }
        unset($engine->layout['pos']);
        $engine->treePos = pack('q6', ...$packed);
    }

    /**
     * A copy of a paired node made with `with...()` keeps the facts the readonly node does not hold.
     */
    private function keepFacts(TypedNode $typed, Node $engine): void
    {
        if ($this->edited->offsetExists($typed)) {
            $engine->layout += array_intersect_key($this->edited[$typed]->layout, array_flip(self::CARRIED));
        }
        $pos = property_exists($typed, 'pos') ? $typed->pos : null;
        $origin = $pos instanceof Position && $this->positions->offsetExists($pos) ? $this->positions[$pos] : null;
        if ($origin === null || $origin->type !== $engine->type) {
            return;
        }
        $engine->ownStart = $origin->ownStart;
        $engine->file = $origin->file;
        $engine->includeChain = $origin->includeChain;
        $engine->sourceName = $origin->sourceName;
        $engine->lines = $origin->lines;
        $engine->layout = $origin->layout;
    }

    private function remember(TypedNode $typed, Node $node): void
    {
        if ($this->seen !== null) {
            $this->seen[$typed] = $node;
        }
        $pos = property_exists($typed, 'pos') ? $typed->pos : null;
        if ($pos instanceof Position) {
            $this->positions[$pos] = $node;
        }
    }

    private function pair(TypedNode $typed, Node $node): void
    {
        $this->engine[$typed] = $node;
        $this->remember($typed, $node);
        $this->carries = $this->carries || $this->hasCarried($node);
        foreach (get_object_vars($typed) as $field => $value) {
            if ($field === 'children' && is_array($value)) {
                $this->pairList($value, $node->children ?? []);
            } elseif ($value instanceof TypedNode && ($node->f[$field] ?? null) instanceof Node) {
                $this->pair($value, $node->f[$field]);
            } elseif ($value instanceof NodeSlots) {
                $slots = $node->f['slots'] ?? [];
                foreach ($value->items as $name => $list) {
                    $engine = is_array($slots) ? $slots[$name] ?? [] : [];
                    $this->pairList($list, is_array($engine) ? $engine : []);
                }
            } elseif (is_array($value)) {
                $this->pairList($value, is_array($node->f[$field] ?? null) ? $node->f[$field] : []);
            }
        }
    }

    /**
     * @param array<mixed> $typed
     * @param array<mixed> $engine
     */
    private function pairList(array $typed, array $engine): void
    {
        foreach ($typed as $at => $item) {
            $match = $engine[$at] ?? null;
            if ($item instanceof TypedNode && $match instanceof Node) {
                $this->pair($item, $match);
            }
        }
    }
}
