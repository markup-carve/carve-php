<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use HashContext;
use MarkupCarve\Carve\Ast\Generated\Abbreviation;
use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Generated\Table;
use MarkupCarve\Carve\Ast\Generated\TableCell;
use MarkupCarve\Carve\Ast\Generated\Text;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Json\TreeEncoder;
use MarkupCarve\Carve\Json\TreeEquality;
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
     * @var \WeakMap<\MarkupCarve\Carve\Ast\Generated\Document, string>
     */
    private WeakMap $prints;

    /**
     * @var \WeakMap<\MarkupCarve\Carve\Ast\Generated\Document, array{string, array<string, string>}>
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
     * @var array<string, array{int, int}>
     */
    private array $ranges = [];

    /**
     * @param \MarkupCarve\Carve\Writer\ReadonlyInput $arrays
     * @param bool $written Whether the nodes printed are written nodes, whose array form is their whole field set.
     */
    public function __construct(private ReadonlyInput $arrays, public readonly bool $written = false)
    {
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
     * The array forms the prints hash, which the steps that still walk arrays read a read-back node's fields in.
     */
    public function arrays(): ReadonlyInput
    {
        return $this->arrays;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Generated\Document $tree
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
     * The fields equality keeps, by name in its order, as `ReadonlyInput` spells the node.
     *
     * @return array<string, mixed>
     */
    private function fields(Node $node, bool $spanMarks): array
    {
        $type = $node->type()->value;
        // Generated nodes hold public properties only, so the cast keys them by name, without access checks.
        $all = (array)$node;
        $hasKey = isset($all['key']);
        $kept = ['type' => $type];
        foreach ($all as $name => $value) {
            if ($value === null || !is_string($name) || $name === 'id' || TreeEquality::skipped($type, $name, $hasKey, $spanMarks)) {
                continue;
            }
            if (isset(TreeEncoder::OMIT_EMPTY[$name]) && $this->arrays->value($value) === []) {
                continue;
            }
            $kept[$name] = $value;
        }
        if ($node instanceof Abbreviation && $node->expansion !== null && !$this->arrays->spendExpansion($node->expansion)) {
            unset($kept['expansion']);
        }
        ksort($kept);

        return $kept;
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
        $fields = $this->fields($node, $spanMarks);
        $this->stream .= 'm' . count($fields) . ':';
        foreach ($fields as $name => $value) {
            $this->stream .= 's:' . strlen($name) . ':"' . $name . '";';
            $this->value($value, $spanMarks);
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
        $fields = $this->fields($node, $spanMarks);
        $this->stream .= 'm' . count($fields) . ':';
        foreach ($fields as $name => $value) {
            $this->stream .= 's:' . strlen($name) . ':"' . $name . '";';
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
                $this->value($item, $spanMarks);
            }

            return;
        }
        // Scalars, value objects, JSON payloads and lists that join text: the array form, hashed as the array tree is.
        $chunk = $this->whole ? PHP_INT_MAX : self::CHUNK;
        TreeEquality::feed($this->context, $this->stream, $this->arrays->value($value), $spanMarks, $chunk);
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
