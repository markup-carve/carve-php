<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use Closure;
use MarkupCarve\Carve\Ast\BlockContent;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Abbreviation;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\CitationGroup;
use MarkupCarve\Carve\Ast\Node\Code;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Footnote;
use MarkupCarve\Carve\Ast\Node\HardBreak;
use MarkupCarve\Carve\Ast\Node\Image;
use MarkupCarve\Carve\Ast\Node\IncludeNode;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\LinkReferenceDefinition;
use MarkupCarve\Carve\Ast\Node\LiteralInline;
use MarkupCarve\Carve\Ast\Node\Math;
use MarkupCarve\Carve\Ast\Node\RawInline;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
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
    public const NAMING_FIELDS = ['form', 'src', 'href', 'name', 'target'];

    private NodeRead $read;

    private BlankLineNodes $blank;

    public function __construct()
    {
        $this->read = new NodeRead();
        $this->blank = new BlankLineNodes();
    }

    /**
     * @return array<string, \MarkupCarve\Carve\Writer\WrittenLeaf> In document order.
     */
    public function in(Document $tree): array
    {
        $leaves = [];
        $this->addBlock($tree, '', $leaves, new LentDefinitions($tree));

        return $leaves;
    }

    /**
     * What tells each link and footnote definition of `$tree` apart, by path.
     *
     * @return array<string, string>
     */
    public function definitions(Document $tree): array
    {
        $found = [];
        $pending = [['', $tree]];
        while ($pending !== []) {
            [$path, $node] = array_pop($pending);
            if ($node instanceof LinkReferenceDefinition) {
                $found[$path] = implode(' ', [$node->type()->value, $this->read->foldedKey($node), $node->href]);
            } elseif ($node instanceof Footnote) {
                $found[$path] = $node->type()->value . ' ' . $this->read->foldedKey($node);
            }
            foreach ($this->read->childList($node) as $at => $child) {
                if ($child instanceof BlockContent && !$child instanceof BlockExtension && !$child instanceof IncludeNode) {
                    $pending[] = [$path . '/children/' . $at, $child];
                }
            }
        }

        return $found;
    }

    /**
     * Adds the nodes that the copied `$raw` of the citation group at `$path` reads as.
     */
    private function addCited(string $raw, string $path, WrittenLeaf $leaf): void
    {
        foreach ($leaf->definitions === null ? [] : $this->in($leaf->definitions->read($raw)) as $at => $read) {
            foreach ($read->nodes as $inner => $node) {
                $leaf->nodes[$path . '/raw' . $inner] = $node;
                $leaf->citedPaths[$path . '/raw' . $inner] = true;
            }
            foreach ($read->lists as $nodes) {
                $leaf->cited[$path][$path . '/raw' . $at] = $nodes;
            }
        }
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
     * @param \MarkupCarve\Carve\Writer\LentDefinitions $definitions
     */
    private function addBlock(Node $node, string $path, array &$leaves, LentDefinitions $definitions): void
    {
        if ($node instanceof IncludeNode) {
            // It is written as its path.
            return;
        }
        if ($node instanceof BlockExtension) {
            // Its source stands for what it holds.
            $inner = [];
            $this->addBlockFields($node, $path, $inner, $definitions);
            foreach ($inner as $at => $leaf) {
                $leaf->nodes = [];
                $leaf->extensions = [];
                $leaves[$at] = $leaf;
            }

            return;
        }
        $this->addBlockFields($node, $path, $leaves, $definitions);
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     * @param array<string, \MarkupCarve\Carve\Writer\WrittenLeaf> $leaves
     * @param \MarkupCarve\Carve\Writer\LentDefinitions $definitions
     */
    private function addBlockFields(Node $node, string $path, array &$leaves, LentDefinitions $definitions): void
    {
        foreach ($this->read->walkedValues($node) as $field => $value) {
            $at = $path . '/' . $field;
            if ($value instanceof Node) {
                $this->addBlock($value, $at, $leaves, $definitions);
            } elseif (is_array($value) && $this->isLeaf($node, $field)) {
                $leaf = new WrittenLeaf($definitions);
                $leaves[$at] = $leaf;
                /** @var array<\MarkupCarve\Carve\Ast\Node> $nodes */
                $nodes = $value;
                $leaf->lists[$at] = $nodes;
                foreach ($value as $index => $child) {
                    // Only a node needs the letters of its texts.
                    if ($child instanceof Text) {
                        $leaf->texts[] = $child;
                        $leaf->holdsBlankLine = $leaf->holdsBlankLine || $this->blank->endsParagraph($child);
                    } elseif ($child instanceof Node) {
                        $this->addInline($child, $at . '/' . $index, $leaf, false);
                    }
                }
            } elseif (is_array($value)) {
                foreach ($value as $index => $child) {
                    if ($child instanceof Node) {
                        $this->addBlock($child, $at . '/' . $index, $leaves, $definitions);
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
        if (($node instanceof Text || $node instanceof Image || $this->isSpan($node)) && $this->blank->endsParagraph($node)) {
            $leaf->holdsBlankLine = true;
        }
        if ($node instanceof Text) {
            if (!$keyed) {
                $leaf->texts[] = $node;
            }

            return $this->lettersOf($node->value);
        }
        if ($this->isSpan($node)) {
            $leaf->spans[] = $node;
            $leaf->spanPaths[$path] = true;
            $leaf->nodes[$path] = $node->type()->value . WrittenLeaf::CONTENT . $this->read->value($node);

            return $this->lettersOf($this->read->value($node));
        }
        if ($node instanceof Abbreviation) {
            $leaf->nodes[$path] = $node->type()->value . ' ' . $node->key . WrittenLeaf::CONTENT;

            return $this->lettersOf($node->key);
        }
        if ($node instanceof SoftBreak || $node instanceof HardBreak) {
            $leaf->nodes[$path] = $node->type()->value . WrittenLeaf::CONTENT;

            return '';
        }
        if ($node instanceof InlineExtension) {
            if ($node->source === null && !str_contains($node->name, Position::QUALIFIED_NAME_SEPARATOR)) {
                $leaf->extensions[$node->name][$path] = $node;
                $leaf->nodes[$path] = $node->type()->value . ' ' . $node->name . WrittenLeaf::CONTENT;
                $this->addFields($node, $path, $leaf, $keyed);

                return '';
            }
            // Its source stands for what it holds.
            $leaf->extensions[$node->source->name ?? $node->name][$path] = $node;
            $inner = new WrittenLeaf();
            $this->addFields($node, $path, $inner, $keyed);
            array_push($leaf->texts, ...$inner->texts);
            array_push($leaf->spans, ...$inner->spans);

            return '';
        }
        if ($node instanceof CitationGroup) {
            $this->addCited($node->raw, $path, $leaf);
        }
        $letters = $this->addFields($node, $path, $leaf, $keyed || $this->isKeyed($node));
        $name = $node->type()->value;
        // The definition gives the target of a reference, so its key names it.
        $key = $this->read->foldedKey($node);
        if ($key !== null) {
            $name .= '  ' . $key;
        } else {
            foreach (self::NAMING_FIELDS as $field) {
                $name .= ' ' . $this->read->string($node, $field);
            }
        }
        $leaf->nodes[$path] = $name . WrittenLeaf::CONTENT . substr($letters, 0, self::LETTERS);

        return substr($letters, 0, self::LETTERS);
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     * @param \MarkupCarve\Carve\Writer\WrittenLeaf $leaf
     * @param bool $keyed Whether the node stands in the label of a reference or is one.
     *
     * @return string The first letters of what the node holds.
     */
    private function addFields(Node $node, string $path, WrittenLeaf $leaf, bool $keyed): string
    {
        $letters = '';
        foreach ($this->read->walkedValues($node) as $field => $value) {
            $at = $path . '/' . $field;
            if ($value instanceof Node) {
                $letters .= $this->addInline($value, $at, $leaf, $keyed);
            } elseif (is_array($value)) {
                $letters .= $this->addInlines($value, $at, $leaf, $keyed);
            }
        }

        return $letters;
    }

    private function lettersOf(string $value): string
    {
        $letters = ctype_alnum($value) ? $value
            : preg_replace('/[^\p{L}\p{N}]+/u', '', $value)
            // The read-back holds a replacement character for each byte that is no UTF-8.
            ?? preg_replace('/[^\p{L}\p{N}]+/u', '', mb_scrub($value, 'UTF-8'));

        return substr((string)$letters, 0, self::LETTERS);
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
