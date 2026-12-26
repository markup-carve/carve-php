<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use HashContext;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Abbreviation;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\Node\TableCell;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Generated\WriterPositions as Position;
use MarkupCarve\Carve\Json\TreeEncoder;
use MarkupCarve\Carve\Json\TreeEquality;
use MarkupCarve\Carve\Writer\Check\SpanMarkRows;
use WeakMap;

/**
 * `TreeEquality::fingerprint()` and `fingerprintParts()` of a readonly read-back, hashed from its nodes with the bytes
 * the writer's array form of the same tree hashes to, and kept per tree. A parse has already held its expansions to the
 * budget `ReadonlyInput` spends, so the order of the spend here cannot drop one.
 *
 * @internal
 */
final class ReadbackPrint
{
    /**
     * The stream length at which a fingerprint hands its bytes to the hash.
     *
     * @var int
     */
    private const CHUNK = 65536;

    /**
     * @var \WeakMap<\MarkupCarve\Carve\Ast\Node\Document, string>
     */
    private WeakMap $prints;

    /**
     * @var \WeakMap<\MarkupCarve\Carve\Ast\Node\Document, array{string, array<string, string>}>
     */
    private WeakMap $parts;

    /**
     * The walk in progress: the stream, whether it keeps every byte and the hash it feeds.
     */
    private string $stream = '';

    private bool $whole = false;

    private HashContext $context;

    /**
     * @var array<string, true>
     */
    private array $stop = [];

    /**
     * `fieldOrder()` by node class, whether the node holds a `key`, and whether its table has span marks.
     *
     * @var array<class-string, array<int, array<int, array{string, array<string, string>, array<string, true>}>>>
     */
    private array $orders = [];

    /**
     * @var array<string, array{int, int}>
     */
    private array $ranges = [];

    /**
     * @param \MarkupCarve\Carve\Writer\ReadonlyInput $arrays
     * @param bool $written Whether the nodes printed are written nodes, whose array form is their whole field set.
     */

    /**
     * @param \MarkupCarve\Carve\Writer\ReadonlyInput $arrays
     * @param bool $written
     * @param \MarkupCarve\Carve\Writer\Check\SpanMarkRows|null $marks C2-W-145: the rows of the written tree the Stage B
     *   passes compare with marks, shared by every view these prints make.
     */
    public function __construct(
        private ReadonlyInput $arrays,
        public readonly bool $written = false,
        public readonly ?SpanMarkRows $marks = null,
    ) {
        $this->prints = new WeakMap();
        $this->parts = new WeakMap();
        $this->context = hash_init('xxh128');
    }

    public function print(Document $tree): string
    {
        $print = $this->prints[$tree] ?? $this->parts[$tree][0] ?? null;
        if ($print !== null) {
            return $print;
        }
        $this->start($tree, false);
        $this->node($tree, false);
        hash_update($this->context, $this->stream);
        $this->stream = '';

        return $this->prints[$tree] = hash_final($this->context);
    }

    /**
     * `print()` of a node of a read-back, which the parse already held to its expansion budget.
     */
    public function printNode(Node $node): string
    {
        if ($node instanceof Document) {
            return $this->print($node);
        }
        $this->context = hash_init('xxh128');
        $this->stream = '';
        $this->whole = false;
        $this->arrays->unbounded();
        $this->node($node, false);
        hash_update($this->context, $this->stream);
        $this->stream = '';

        return hash_final($this->context);
    }

    /**
     * Whether two trees have the same print, decided by walking both at once instead of hashing each. True only where
     * the walk proves it; a pair it cannot decide is false, so a caller compares the prints then.
     */
    public function proven(Node $a, Node $b): bool
    {
        return $this->sameNode($a, $b, false);
    }

    /**
     * `proven()` of two trees but for fields of `$b`.
     *
     * @param \MarkupCarve\Carve\Ast\Node $a
     * @param \MarkupCarve\Carve\Ast\Node $b
     * @param array<string, bool> $lost True at the path of each such field, false at the paths that lead to one.
     */
    public function provenBeside(Node $a, Node $b, array $lost): bool
    {
        return $this->sameBeside($a, $b, $lost, '', false);
    }

    /**
     * The array forms the prints hash, which the steps that still walk arrays read a read-back node's fields in.
     */
    public function arrays(): ReadonlyInput
    {
        return $this->arrays;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node\Document $tree
     * @param array<string, true> $stop The node types below which no part is kept.
     *
     * @return array{string, array<string, string>}
     */
    public function parts(Document $tree, array $stop): array
    {
        $known = $this->parts[$tree] ?? null;
        if ($known !== null && $this->stop === $stop) {
            return $known;
        }
        $this->start($tree, true);
        $this->stop = $stop;
        $this->ranges = [];
        $this->nodeParts($tree, false, '');
        $stream = $this->stream;
        $this->stream = '';
        $parts = [];
        foreach ($this->ranges as $path => [$start, $end]) {
            $parts[$path] = hash('xxh128', substr($stream, $start, $end - $start));
        }
        $this->ranges = [];

        return $this->parts[$tree] = [hash('xxh128', $stream), $parts];
    }

    private function start(Document $tree, bool $whole): void
    {
        $this->context = hash_init('xxh128');
        $this->stream = '';
        $this->whole = $whole;
        $this->arrays->begin($tree);
    }

    /**
     * The fields equality keeps, by name in its order, as `ReadonlyInput` spells the node, and the serialized names.
     *
     * @return array{array<string, mixed>, array<string, string>}
     */
    private function fields(Node $node, bool $spanMarks): array
    {
        [$type, $order, $omitEmpty] = $this->order($node, $spanMarks);
        $kept = [];
        foreach ($order as $name => $_) {
            $value = $name === 'type' ? $type : $node->{$name};
            if ($value === null || (isset($omitEmpty[$name]) && $this->arrays->value($value) === [])) {
                continue;
            }
            $kept[$name] = $value;
        }
        if ($node instanceof Abbreviation && $node->expansion !== null && !$this->arrays->spendExpansion($node->expansion)) {
            unset($kept['expansion']);
        }

        return [$kept, $order];
    }

    /**
     * The node type, the fields a print keeps for the node, in its order with their spellings, and those of them it
     * leaves out when empty.
     *
     * @return array{string, array<string, string>, array<string, true>}
     */
    private function order(Node $node, bool $spanMarks): array
    {
        // Generated nodes hold public properties only; the order names the ones equality keeps, so no other is read.
        $hasKey = isset($node->key);

        $hidesSource = $node instanceof InlineExtension && !str_contains($node->name, Position::QUALIFIED_NAME_SEPARATOR);

        return $this->orders[$node::class][$hidesSource ? 2 : (int)$hasKey][(int)$spanMarks] ??= $this->fieldOrder(
            $node->type()->value,
            array_diff(array_keys(get_object_vars($node)), $hidesSource ? ['source', 'fallback', 'version'] : []),
            $hasKey,
            $spanMarks,
        );
    }

    /**
     * The fields `fields()` can keep for a node class, in the sorted order of the fingerprint, each with its spelling,
     * and those of them a fingerprint leaves out when empty.
     *
     * @param string $type
     * @param array<int|string> $names
     * @param bool $hasKey
     * @param bool $spanMarks
     *
     * @return array{string, array<string, string>, array<string, true>} The node type, the names and the omitted ones.
     */
    private function fieldOrder(string $type, array $names, bool $hasKey, bool $spanMarks): array
    {
        $kept = ['type' => 's:4:"type";'];
        foreach ($names as $name) {
            if (is_string($name) && $name !== 'id' && !TreeEquality::skipped($type, $name, $hasKey, $spanMarks)) {
                $kept[$name] = 's:' . strlen($name) . ':"' . $name . '";';
            }
        }
        ksort($kept);

        return [$type, $kept, array_intersect_key(TreeEncoder::OMIT_EMPTY, $kept)];
    }

    private function node(Node $node, bool $spanMarks): void
    {
        if (!$this->whole && strlen($this->stream) > self::CHUNK) {
            hash_update($this->context, $this->stream);
            $this->stream = '';
        }
        if ($node instanceof Table) {
            $spanMarks = $this->hasSpanMarks($node);
        }
        [$fields, $spelled] = $this->fields($node, $spanMarks);
        $this->stream .= 'm' . count($fields) . ':';
        foreach ($fields as $name => $value) {
            if (is_string($value)) {
                $this->stream .= $spelled[$name] . 's:' . strlen($value) . ':"' . $value . '";';
            } else {
                $this->stream .= $spelled[$name];
                $this->value($value, $spanMarks);
            }
        }
    }

    /**
     * `fingerprintParts()` below the root: `$node` holds children, and the walk follows them unless its type stops it.
     */
    private function nodeParts(Node $node, bool $spanMarks, string $path): void
    {
        $start = strlen($this->stream);
        // In a table with span marks the node is spelled otherwise than alone.
        $alone = !$spanMarks;
        // Only a node with content of its own gets a part, so nested blocks do not hash the same bytes again.
        $own = false;
        if ($node instanceof Table) {
            $spanMarks = $this->hasSpanMarks($node);
        }
        [$fields, $spelled] = $this->fields($node, $spanMarks);
        $this->stream .= 'm' . count($fields) . ':';
        foreach ($fields as $name => $value) {
            $this->stream .= $spelled[$name];
            if ($name !== 'children' || !is_array($value) || !array_is_list($value) || $this->hasTextPair($value)) {
                $own = $own || $name === 'children';
                $this->value($value, $spanMarks);

                continue;
            }
            $this->stream .= 'l' . count($value) . ':';
            foreach ($value as $k => $child) {
                if ($child instanceof Node && !isset($this->stop[$child->type()->value]) && is_array($child->children ?? null)) {
                    $this->nodeParts($child, $spanMarks, $path . '/children/' . $k);
                } else {
                    $own = true;
                    $this->value($child, $spanMarks);
                }
            }
        }
        if ($alone && $own) {
            $this->ranges[$path] = [$start, strlen($this->stream)];
        }
    }

    private function value(mixed $value, bool $spanMarks): void
    {
        if (is_string($value)) {
            $this->stream .= 's:' . strlen($value) . ':"' . $value . '";';

            return;
        }
        if ($value instanceof Node) {
            $this->node($value, $spanMarks);

            return;
        }
        if (is_array($value) && array_is_list($value) && $this->nodeList($value)) {
            $this->stream .= 'l' . count($value) . ':';
            foreach ($value as $item) {
                if ($item instanceof Node) {
                    $this->node($item, $spanMarks);
                } elseif (is_string($item)) {
                    $this->stream .= 's:' . strlen($item) . ':"' . $item . '";';
                }
            }

            return;
        }
        // Scalars, value objects, JSON payloads and lists that join text: the array form, hashed as the array tree is.
        $chunk = $this->whole ? PHP_INT_MAX : self::CHUNK;
        TreeEquality::feed($this->context, $this->stream, $this->arrays->value($value), $spanMarks, $chunk);
    }

    private function sameNode(Node $a, Node $b, bool $spanMarks): bool
    {
        // An expansion is printed only within the budget of its own tree, so the prints decide it.
        if (
            $a::class !== $b::class || isset($a->key) !== isset($b->key)
            || ($a instanceof Abbreviation && $b instanceof Abbreviation && ($a->expansion !== null || $b->expansion !== null))
        ) {
            return false;
        }
        if ($a instanceof Table && $b instanceof Table) {
            $spanMarks = $this->hasSpanMarks($a);
            if ($spanMarks !== $this->hasSpanMarks($b)) {
                return false;
            }
        }
        [, $order, $omitEmpty] = $this->order($a, $spanMarks);
        foreach ($order as $name => $_) {
            if ($name === 'type') {
                continue;
            }
            // Most fields are unset or plain values, which need no form.
            $left = $a->{$name};
            $right = $b->{$name};
            if ($left === null || $right === null || is_scalar($left) || is_scalar($right)) {
                if ($left !== $right) {
                    return false;
                }
            } elseif (!$this->sameField($a, $b, $name, isset($omitEmpty[$name]), $spanMarks)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $a
     * @param \MarkupCarve\Carve\Ast\Node $b
     * @param array<string, bool> $lost
     * @param string $path
     * @param bool $spanMarks
     */
    private function sameBeside(Node $a, Node $b, array $lost, string $path, bool $spanMarks): bool
    {
        if ($a::class !== $b::class || isset($a->key) !== isset($b->key) || $a instanceof Abbreviation) {
            return false;
        }
        if ($a instanceof Table && $b instanceof Table) {
            $spanMarks = $this->hasSpanMarks($a);
            if ($spanMarks !== $this->hasSpanMarks($b)) {
                return false;
            }
        }
        [, $order, $omitEmpty] = $this->order($a, $spanMarks);
        foreach (array_keys($order) as $name) {
            $isLost = $lost[$path . '/' . $name] ?? null;
            if ($name === 'type' || $isLost === true) {
                continue;
            }
            $same = $a->{$name} === $b->{$name} || ($isLost === null
                ? $this->sameField($a, $b, $name, isset($omitEmpty[$name]), $spanMarks)
                : $this->sameItemsBeside($a, $b, $name, $lost, $path . '/' . $name, $spanMarks));
            if (!$same) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $a
     * @param \MarkupCarve\Carve\Ast\Node $b
     * @param string $name
     * @param array<string, bool> $lost
     * @param string $path
     * @param bool $spanMarks
     */
    private function sameItemsBeside(Node $a, Node $b, string $name, array $lost, string $path, bool $spanMarks): bool
    {
        $left = $a->{$name};
        $right = $b->{$name};
        if (!is_array($left) || !is_array($right) || count($left) !== count($right) || !$this->nodeList($left)) {
            return false;
        }
        foreach ($left as $at => $item) {
            $other = $right[$at] ?? null;
            if (!$item instanceof Node || !$other instanceof Node) {
                return false;
            }
            $below = $path . '/' . $at;
            $same = isset($lost[$below]) ? $this->sameBeside($item, $other, $lost, $below, $spanMarks)
                : $this->sameNode($item, $other, $spanMarks);
            if (!$same) {
                return false;
            }
        }

        return true;
    }

    private function sameField(Node $a, Node $b, string $name, bool $omitEmpty, bool $spanMarks): bool
    {
        $left = $a->{$name};
        $right = $b->{$name};
        if ($left instanceof Node || $right instanceof Node) {
            return $left instanceof Node && $right instanceof Node && !$omitEmpty && $this->sameNode($left, $right, $spanMarks);
        }
        if (is_array($left) && is_array($right)) {
            $list = array_is_list($left) && $this->nodeList($left);
            if ($list !== (array_is_list($right) && $this->nodeList($right))) {
                return false;
            }
            if ($list) {
                return !$omitEmpty && $this->sameItems($a, $b, $name, $spanMarks);
            }
        }

        // Both are printed from their array form: equal forms are equal prints.
        return $this->arrays->value($left) === $this->arrays->value($right);
    }

    /**
     * The node lists `$name` of the two nodes, item by item.
     */
    private function sameItems(Node $a, Node $b, string $name, bool $spanMarks): bool
    {
        $left = $a->{$name};
        $right = $b->{$name};
        if (!is_array($left) || !is_array($right) || count($left) !== count($right)) {
            return false;
        }
        foreach ($left as $at => $item) {
            $other = $right[$at] ?? null;
            $same = $item instanceof Node
                ? $other instanceof Node && $this->sameNode($item, $other, $spanMarks)
                : $item === $other;
            if (!$same) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether the list holds only nodes and strings, with no two text nodes in a row (C2-A-040 joins those).
     *
     * @param array<mixed> $list
     */
    private function nodeList(array $list): bool
    {
        foreach ($list as $item) {
            if (!$item instanceof Node && !is_string($item)) {
                return false;
            }
        }

        return !$this->hasTextPair($list);
    }

    /**
     * @param array<mixed> $list
     */
    private function hasTextPair(array $list): bool
    {
        $text = false;
        foreach ($list as $item) {
            $isText = $item instanceof Text;
            if ($isText && $text) {
                return true;
            }
            $text = $isText;
        }

        return false;
    }

    /**
     * C2-A-093: a cell of the rows of the table carries a span mark.
     */
    private function hasSpanMarks(Table $table): bool
    {
        foreach ($this->childrenOf($table) as $group) {
            foreach ($this->childrenOf($group) as $row) {
                foreach ($this->childrenOf($row) as $cell) {
                    if ($cell instanceof TableCell && $cell->span !== null) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * @return array<\MarkupCarve\Carve\Ast\Node>
     */
    private function childrenOf(Node $node): array
    {
        $out = [];
        foreach (is_array($node->children ?? null) ? $node->children : [] as $child) {
            if ($child instanceof Node) {
                $out[] = $child;
            }
        }

        return $out;
    }
}
