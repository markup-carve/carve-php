<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use Closure;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Code;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\LiteralInline;
use MarkupCarve\Carve\Ast\Node\Math;
use MarkupCarve\Carve\Ast\Node\RawInline;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Generated\WriterInline as Atom;
use MarkupCarve\Carve\Generated\WriterPositions as Position;
use MarkupCarve\Carve\Node as TreeNode;

/**
 * The lists of inline content in a tree by path, captions, titles and rubies included.
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 *
 * @internal
 */
final readonly class WrittenLeaves
{
    /**
     * How many bytes of its letters tell a node apart. The limit keeps the cost of nested nodes linear.
     *
     * @var int
     */
    private const LETTERS = 32;

    /**
     * @var array<string>
     */
    private const NAMING_FIELDS = ['form', 'src', 'href', 'name', 'target'];

    private NodeRead $read;

    public function __construct()
    {
        $this->read = new NodeRead();
    }

    /**
     * @return array<string, \MarkupCarve\Carve\Writer\WrittenLeaf> In document order.
     */
    public function in(Document $tree): array
    {
        $leaves = [];
        $this->addBlock($tree, '', $leaves);

        return $leaves;
    }

    /**
     * `$tree` with the texts of the leaves at `$paths` changed by `$change`, which takes a text and whether a backtick
     * follows it in the next text.
     *
     * @param \MarkupCarve\Carve\Ast\Node\Document $tree
     * @param array<string, \MarkupCarve\Carve\Writer\WrittenLeaf> $paths
     * @param \Closure(string, bool): string $change
     */
    public function with(Document $tree, array $paths, Closure $change): Document
    {
        return $this->withLeaves($tree, '', $paths, $change);
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     * @param array<string, \MarkupCarve\Carve\Writer\WrittenLeaf> $leaves
     */
    private function addBlock(Node $node, string $path, array &$leaves): void
    {
        foreach ($this->read->walkedValues($node) as $field => $value) {
            $at = $path . '/' . $field;
            if ($value instanceof Node) {
                $this->addBlock($value, $at, $leaves);
            } elseif (is_array($value) && $this->isLeaf($node, $field)) {
                $leaves[$at] = new WrittenLeaf();
                $this->addInlines($value, $at, $leaves[$at], false);
            } elseif (is_array($value)) {
                foreach ($value as $index => $child) {
                    if ($child instanceof Node) {
                        $this->addBlock($child, $at . '/' . $index, $leaves);
                    }
                }
            }
        }
    }

    private function isLeaf(Node $node, string $field): bool
    {
        return $field === 'title' || ($field === 'children' && isset(TreeNode::INLINE_PARENTS[$node->type()->value]));
    }

    /**
     * Whether the label of the reference `$node` is its key.
     */
    private function isKeyed(Node $node): bool
    {
        return in_array($this->read->string($node, 'refForm'), Position::CONTENT_KEYS, true);
    }

    /**
     * Whether `$node` is written between backticks.
     */
    private function isSpan(Node $node): bool
    {
        return $node instanceof Code || $node instanceof Math || $node instanceof LiteralInline || $node instanceof RawInline;
    }

    /**
     * @param array<DecodedValue> $nodes
     * @param string $path
     * @param \MarkupCarve\Carve\Writer\WrittenLeaf $leaf
     * @param bool $keyed Whether the nodes stand in the label of a reference.
     *
     * @return string The first letters of the nodes.
     */
    private function addInlines(array $nodes, string $path, WrittenLeaf $leaf, bool $keyed): string
    {
        $letters = '';
        foreach ($nodes as $index => $node) {
            if ($node instanceof Node) {
                $letters = substr($letters . $this->addInline($node, $path . '/' . $index, $leaf, $keyed), 0, self::LETTERS);
            }
        }

        return $letters;
    }

    private function addInline(Node $node, string $path, WrittenLeaf $leaf, bool $keyed): string
    {
        if ($node instanceof Text) {
            if (!$keyed) {
                $leaf->texts[] = $node;
            }

            return $this->lettersOf($node->value);
        }
        if ($this->isSpan($node)) {
            $leaf->spans[] = $node;
            $leaf->nodes[$path] = $node->type()->value . ' ' . $this->read->value($node);

            return $this->lettersOf($this->read->value($node));
        }
        $isKeyed = $keyed || $this->isKeyed($node);
        $letters = '';
        foreach ($this->read->walkedValues($node) as $field => $value) {
            $at = $path . '/' . $field;
            if ($value instanceof Node) {
                $letters .= $this->addInline($value, $at, $leaf, $isKeyed);
            } elseif (is_array($value)) {
                $letters .= $this->addInlines($value, $at, $leaf, $isKeyed);
            }
        }
        $names = array_map(fn (string $field): string => (string)$this->read->string($node, $field), self::NAMING_FIELDS);
        $leaf->nodes[$path] = implode(' ', [$node->type()->value, ...$names, substr($letters, 0, self::LETTERS)]);

        return substr($letters, 0, self::LETTERS);
    }

    private function lettersOf(string $value): string
    {
        return substr((string)preg_replace('/[^\p{L}\p{N}]+/u', '', $value), 0, self::LETTERS);
    }

    /**
     * @template T of \MarkupCarve\Carve\Ast\Node
     *
     * @param T $node
     * @param string $path
     * @param array<string, \MarkupCarve\Carve\Writer\WrittenLeaf> $paths
     * @param \Closure(string, bool): string $change
     *
     * @return T
     */
    private function withLeaves(Node $node, string $path, array $paths, Closure $change): Node
    {
        $changed = [];
        foreach ($this->read->walkedValues($node) as $field => $value) {
            $at = $path . '/' . $field;
            $copy = $value;
            if ($value instanceof Node) {
                $copy = $this->withLeaves($value, $at, $paths, $change);
            } elseif (is_array($value) && $this->isLeaf($node, $field)) {
                $copy = isset($paths[$at]) ? $this->withTexts($value, $change) : $value;
            } elseif (is_array($value)) {
                $copy = [];
                foreach ($value as $index => $child) {
                    $copy[$index] = $child instanceof Node ? $this->withLeaves($child, $at . '/' . $index, $paths, $change) : $child;
                }
            }
            if ($copy !== $value) {
                $changed[$field] = $copy;
            }
        }

        return $changed === [] ? $node : $this->read->with($node, $changed);
    }

    /**
     * @param array<DecodedValue> $nodes
     * @param \Closure(string, bool): string $change
     *
     * @return array<DecodedValue>
     */
    private function withTexts(array $nodes, Closure $change): array
    {
        $beforeTick = false;
        foreach (array_reverse($nodes, true) as $at => $node) {
            if ($node instanceof Text) {
                $value = $change($node->value, $beforeTick);
                $nodes[$at] = $value === $node->value ? $node : $this->read->withValue($node, $value);
                $rest = ltrim($node->value, Atom::ESCAPE);
                $beforeTick = $rest === '' ? $beforeTick : $rest[0] === Atom::TICK;

                continue;
            }
            $beforeTick = false;
            if ($node instanceof Node && !$this->isKeyed($node)) {
                $changed = [];
                foreach ($this->read->walkedValues($node) as $field => $value) {
                    $copy = is_array($value) ? $this->withTexts($value, $change) : $value;
                    if ($copy !== $value) {
                        $changed[$field] = $copy;
                    }
                }
                $nodes[$at] = $changed === [] ? $node : $this->read->with($node, $changed);
            }
        }

        return $nodes;
    }
}
