<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use Closure;
use MarkupCarve\Carve\Ast\Generated\AbbreviationDef;
use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Generated\LinkReferenceDefinition;
use MarkupCarve\Carve\Ast\Generated\Math;
use MarkupCarve\Carve\Ast\Generated\Paragraph;
use MarkupCarve\Carve\Ast\Generated\SmartPunctuation;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Ast\Value\Position;
use MarkupCarve\Carve\Block\TypedParse;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Json\TreeEquality;
use MarkupCarve\Carve\Json\TypedTree;
use MarkupCarve\Carve\Layout\LayoutDecoder;
use MarkupCarve\Carve\LayoutResult;
use MarkupCarve\Carve\Options;
use WeakMap;

/**
 * One positioned read-back of a bare writer candidate (C2-W-088 and C2-W-090): the typed parse of the candidate, with
 * its fingerprints, and the array form for the steps that still walk arrays.
 *
 * @internal
 */
final class CompareSession
{
    /**
     * @var array<\MarkupCarve\Carve\Ast\NodeType>
     */
    private const KINDS_TEXT_PARAGRAPH_CELL_PARAGRAPH_LINE = [NodeType::Text, NodeType::Paragraph, NodeType::CellParagraph, NodeType::Line];

    /**
     * @var array<string, array{array<string, true>, array<string, mixed>}>|null
     */
    public ?array $glueMemo = null;

    /**
     * @template T
     *
     * @param \Closure(): T $write
     *
     * @return T
     */
    public function withGlueMemo(Closure $write): mixed
    {
        $outer = $this->glueMemo;
        $this->glueMemo ??= [];
        try {
            return $write();
        } finally {
            $this->glueMemo = $outer;
        }
    }

    /**
     * `tree()` of each read-back, while it lives.
     *
     * @var \WeakMap<\MarkupCarve\Carve\Ast\Generated\Document, array<string, mixed>>
     */
    private WeakMap $trees;

    private ReadonlyInput $arrays;

    private ReadbackPrint $prints;

    private ?Options $parseOptions = null;

    private NodeRead $read;

    /**
     * The node types below which `parts()` keeps no part, as `RepairPlanner::readPrints()`.
     *
     * @var array<string, true>
     */
    private array $partStops;

    public function __construct(private TextWriteContext $text)
    {
        $this->trees = new WeakMap();
        $this->read = new NodeRead();
        $this->arrays = new ReadonlyInput(kinds: true, readBack: true);
        $this->prints = new ReadbackPrint($this->arrays);
        $this->partStops = array_fill_keys(RepairPlanner::INLINE_CONTAINERS, true);
    }

    /**
     * The inline nodes that close with a mark, not a bracket.
     *
     * @var array<int, \MarkupCarve\Carve\Ast\NodeType>
     */
    private const CLOSING_MARK_NODES = [
        NodeType::Superscript,
        NodeType::Subscript,
        NodeType::Emphasis,
        NodeType::Strong,
        NodeType::Underline,
        NodeType::Strike,
        NodeType::Highlight,
        NodeType::Insert,
        NodeType::Delete,
    ];

    /**
     * An unexpected block container can hide more unexpected openers in its descendants.
     *
     * @var array<\MarkupCarve\Carve\Ast\NodeType>
     */
    private const BLOCK_CONTAINERS = [
        NodeType::Div,
        NodeType::Admonition,
        NodeType::BlockQuote,
        NodeType::ListNode,
        NodeType::ListItem,
        NodeType::DefinitionList,
        NodeType::DefinitionDescription,
    ];

    /**
     * The source bytes the read-back memo keeps. A longer source is kept only where the caller reads it again, and
     * only the last one, so a long document holds at most one tree beside the writer's (carve#6413).
     *
     * @var int
     */
    private const MEMO_BYTES = 65536;

    /**
     * @var array{string, \MarkupCarve\Carve\Ast\Generated\Document}|null A read-back `pin()` keeps past the memo's budget.
     */
    private ?array $pinned = null;

    /**
     * @var int
     */
    private const KEPT_SOURCE_BYTES = 4096;

    /**
     * @var int
     */
    private const KEPT_TREES = 8192;

    /**
     * @var int
     */
    private const KEPT_BYTES = 262144;

    /**
     * The last read-backs of the outer write, keyed by source, oldest first and at most `MEMO_BYTES` of source;
     * null outside `memoized()`.
     *
     * @var array<array-key, \MarkupCarve\Carve\Ast\Generated\Document>|null
     */
    private ?array $memo = null;

    /**
     * The bytes of the memo's sources up to `MEMO_BYTES` long.
     */
    private int $memoBytes = 0;

    /**
     * The one memo source longer than `MEMO_BYTES`, if any.
     */
    private ?string $memoLong = null;

    /**
     * @var array<string, \MarkupCarve\Carve\Ast\Generated\Document>|null
     */
    private ?array $keptTrees = null;

    private int $keptBytes = 0;

    /**
     * @param array{
     *     source: string,
     *     text: array<int, int>,
     *     paths: array<int, string>,
     *     nodes: array<int, array{string, string, int, int}>
     * } $candidate
     * @param array<string, mixed> $expected
     * @param array<string, mixed> $options
     * @param string|null $expectedPrint `TreeEquality::fingerprint()` of `$expected`, for a caller that compares often.
     *
     * @return array{
     *     equal: bool,
     *     openers: array<string, array<int, true>>,
     *     moved: array<int, array{string, string, int, int, int}>,
     *     read: \MarkupCarve\Carve\Ast\Generated\Document
     * }
     */
    public function inspect(array $candidate, array $expected, array $options = [], ?string $expectedPrint = null): array
    {
        return $this->compare($candidate, $this->read($candidate['source'], $options), $expected, $expectedPrint);
    }

    /**
     * The read-back of a source: its typed parse with positions.
     *
     * @param string $source
     * @param array<string, mixed> $options
     * @param bool $keep Keep the read-back of a long source too, which the caller reads again.
     * @param \MarkupCarve\Carve\Writer\ReadbackScope|null $scope The scope of the whole document a group reads in; an
     *   array under the `scope` option (`linkKeys`, `abbreviations`, `folded`) gives it too.
     */
    public function read(string $source, array $options = [], bool $keep = false, ?ReadbackScope $scope = null): Document
    {
        $scope ??= $this->optionScope($options['scope'] ?? null);
        $memo = !isset($options['extensions']) && $scope === null && $this->memo !== null;
        $known = $memo ? $this->known($source) : null;
        if ($known !== null) {
            return $known;
        }
        $unscoped = $this->unscopedRead($source, $options, $scope);
        if ($unscoped !== null) {
            return $unscoped;
        }
        // A long typed parse spreads its tree over pages its garbage shares; the free ones go back on both sides, or
        // the writer's next long tree takes new chunks (FormatPeakMemoryTest).
        $long = strlen($source) > self::MEMO_BYTES;
        if ($long) {
            gc_mem_caches();
        }
        $tree = $this->parse($source, isset($options['extensions']) ? ['extensions' => $options['extensions']] : [], $scope);
        if ($long) {
            gc_mem_caches();
        } else {
            HeapPages::release();
        }
        if ($memo && strlen($source) <= self::KEPT_SOURCE_BYTES) {
            $this->keepTree($source, $tree);
        }
        if ($memo && ($keep || strlen($source) <= self::MEMO_BYTES)) {
            $this->remember($source, $tree);
        }

        return $tree;
    }

    /**
     * The kept read-back of `source` without a scope, for a read in an empty scope: that scope only takes the place of
     * the link keys and abbreviations the source defines, so a source that defines none reads the same in it.
     *
     * @param string $source
     * @param array<string, mixed> $options
     * @param \MarkupCarve\Carve\Writer\ReadbackScope|null $scope
     */
    private function unscopedRead(string $source, array $options, ?ReadbackScope $scope): ?Document
    {
        if (
            $scope === null || $this->memo === null || isset($options['extensions'])
            || $scope->linkKeys !== [] || $scope->abbreviations !== []
        ) {
            return null;
        }
        $tree = $this->known($source) ?? ($this->pinned !== null && $this->pinned[0] === $source ? $this->pinned[1] : null);

        return $tree !== null && !$this->definesScope($tree) ? $tree : null;
    }

    /**
     * Keeps the memo's read-back of `source` for a later read in an empty scope, which the memo may have dropped by then.
     */
    public function pin(string $source): void
    {
        $tree = $this->memo !== null && strlen($source) <= self::MEMO_BYTES ? $this->known($source) : null;
        if ($tree !== null) {
            $this->pinned = [$source, $tree];
        }
    }

    /**
     * Whether a read-back holds a link reference definition or an abbreviation definition.
     */
    private function definesScope(Document $tree): bool
    {
        $pending = [$tree];
        while (($node = array_pop($pending)) !== null) {
            if ($node instanceof LinkReferenceDefinition || $node instanceof AbbreviationDef) {
                return true;
            }
            foreach ($this->children($node) as $child) {
                $pending[] = $child;
            }
        }

        return false;
    }

    /**
     * @return array<\MarkupCarve\Carve\Ast\Node>
     */
    private function children(Node $node): array
    {
        $out = [];
        foreach (is_array($node->children ?? null) ? $node->children : [] as $child) {
            if ($child instanceof Node) {
                $out[] = $child;
            }
        }

        return $out;
    }

    /**
     * Adds a read-back as the newest; the oldest go until the short sources fit `MEMO_BYTES`, and only the newest long
     * source stays.
     *
     * @param string $source
     * @param \MarkupCarve\Carve\Ast\Generated\Document $tree
     */
    private function remember(string $source, Document $tree): void
    {
        $length = strlen($source);
        if ($length > self::MEMO_BYTES) {
            if ($this->memoLong !== null) {
                unset($this->memo[$this->memoLong]);
            }
            $this->memoLong = $source;
        } else {
            $this->memoBytes += $length;
        }
        $this->memo[$source] = $tree;
        while ($this->memoBytes > self::MEMO_BYTES) {
            $oldest = (string)array_key_first($this->memo);
            unset($this->memo[$oldest]);
            if (strlen($oldest) > self::MEMO_BYTES) {
                $this->memoLong = null;
            } else {
                $this->memoBytes -= strlen($oldest);
            }
        }
    }

    /**
     * A read-back of `source` that the memo or the kept trees hold, which moves to the end of the memo.
     *
     * @param string $source
     */
    private function known(string $source): ?Document
    {
        $tree = $this->memo[$source] ?? null;
        if ($tree !== null) {
            unset($this->memo[$source]);
            $this->memo[$source] = $tree;

            return $tree;
        }

        return strlen($source) <= self::KEPT_SOURCE_BYTES ? ($this->keptTrees[$source] ?? null) : null;
    }

    /**
     * The parse of `source`, in the scope of an outer document where `scope` names its link keys and abbreviations.
     * Extensions take the engine parse, which applies them.
     *
     * @param string $source
     * @param array<string, mixed> $options
     * @param \MarkupCarve\Carve\Writer\ReadbackScope|null $scope
     */
    private function parse(string $source, array $options, ?ReadbackScope $scope): Document
    {
        if ($options === []) {
            $this->parseOptions ??= Options::from([], ['parse', 'resolve']);

            return (new TypedParse($this->parseOptions))->parse($source, true, scope: $scope)->tree;
        }
        $parsed = $scope === null ? Engine::parse($source, $options) : Engine::parseInScope($source, $options, $scope);

        return TypedTree::fromInternal($parsed, $source);
    }

    /**
     * The typed parse of a source without positions, for a comparison that reads none; not kept. Extensions take the
     * engine parse, which applies them.
     *
     * @param string $source
     * @param array<string, mixed> $options The writer options; only `extensions` is read.
     */
    public function unpositioned(string $source, array $options = []): Document
    {
        if (isset($options['extensions'])) {
            return TypedTree::fromInternal(Engine::parse($source, ['extensions' => $options['extensions']]), null);
        }
        $this->parseOptions ??= Options::from([], ['parse', 'resolve']);

        return (new TypedParse($this->parseOptions))->parse($source, false)->tree;
    }

    /**
     * The typed parse of a source with positions; not kept.
     *
     * @param string $source
     * @param array<string, mixed> $options The writer options; only `extensions` is read.
     */
    public function positioned(string $source, array $options = []): Document
    {
        return $this->parse($source, isset($options['extensions']) ? ['extensions' => $options['extensions']] : [], null);
    }

    /**
     * The read-back of a source with its source-layout record; its tree carries positions. Not kept.
     *
     * @param string $source
     * @param array<string, mixed> $options The writer options; only `extensions` is read.
     */
    public function readWithLayout(string $source, array $options = []): LayoutResult
    {
        if (!isset($options['extensions'])) {
            $this->parseOptions ??= Options::from([], ['parse', 'resolve']);
            $parse = new TypedParse($this->parseOptions);
            if ($parse->takesLayout($source)) {
                return $parse->withLayout($source);
            }
        }
        $parsed = Engine::parseWithLayout($source, isset($options['extensions']) ? ['extensions' => $options['extensions']] : []);

        return new LayoutResult(
            TypedTree::fromInternal($parsed->tree, $source),
            (new LayoutDecoder())->layout($parsed->layout),
            $parsed->diagnostics,
            $parsed->suppressedDiagnostics,
        );
    }

    /**
     * The array form of a read-back, which the steps that walk arrays read: each `pos` as
     * `startOffset << 32 | endOffset` (`TreeEncoder::offsets()`).
     *
     * @return array<string, mixed>
     */
    public function tree(Document $read): array
    {
        return $this->trees[$read] ??= $this->arrays->tree($read);
    }

    /**
     * The fingerprints and field array forms of read-back nodes.
     */
    public function prints(): ReadbackPrint
    {
        return $this->prints;
    }

    /**
     * `TreeEquality::fingerprint()` of the array form of a read-back.
     */
    public function print(Document $read): string
    {
        return $this->prints->print($read);
    }

    /**
     * `RepairPlanner::readPrints()` of the array form of a read-back.
     *
     * @return array{string, array<string, string>}
     */
    public function parts(Document $read): array
    {
        return $this->prints->parts($read, $this->partStops);
    }

    private function optionScope(mixed $scope): ?ReadbackScope
    {
        if (!is_array($scope)) {
            return null;
        }
        $keys = [];
        foreach (is_array($scope['linkKeys'] ?? null) ? $scope['linkKeys'] : [] as $key => $on) {
            if ($on === true) {
                $keys[(string)$key] = true;
            }
        }
        $terms = [];
        foreach (is_array($scope['abbreviations'] ?? null) ? $scope['abbreviations'] : [] as $term => $expansion) {
            if (is_string($expansion)) {
                $terms[(string)$term] = $expansion;
            }
        }

        return new ReadbackScope($keys, $terms, ($scope['folded'] ?? false) === true);
    }

    /**
     * @param string $source
     * @param \MarkupCarve\Carve\Ast\Generated\Document $tree
     */
    private function keepTree(string $source, Document $tree): void
    {
        $length = strlen($source);
        if (count($this->keptTrees ?? []) >= self::KEPT_TREES || $this->keptBytes + $length > self::KEPT_BYTES) {
            $this->keptTrees = [];
            $this->keptBytes = 0;
        }
        $this->keptTrees[$source] = $tree;
        $this->keptBytes += $length;
    }

    /**
     * Runs one outer write with its last read-backs kept: its steps read the same source more than once.
     *
     * @template T
     *
     * @param \Closure(): T $write
     *
     * @return T
     */
    public function memoized(Closure $write): mixed
    {
        $outer = $this->memo;
        $outerMemoBytes = $this->memoBytes;
        $outerLong = $this->memoLong;
        $outerKept = $this->keptTrees;
        $outerBytes = $this->keptBytes;
        $outerPinned = $this->pinned;
        if ($outer === null) {
            $this->text->forgetBlockReads();
        }
        if ($this->memo === null) {
            $this->memo = [];
            $this->memoBytes = 0;
            $this->memoLong = null;
            $this->pinned = null;
        }
        $this->keptTrees ??= [];
        try {
            return $write();
        } finally {
            $this->memo = $outer;
            $this->memoBytes = $outerMemoBytes;
            $this->memoLong = $outerLong;
            $this->keptTrees = $outerKept;
            $this->keptBytes = $outerBytes;
            $this->pinned = $outerPinned;
        }
    }

    public function memoActive(): bool
    {
        return $this->memo !== null;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Generated\Document $read
     * @param array<string, mixed> $expected
     * @param string|null $expectedPrint `TreeEquality::fingerprint()` of `$expected`.
     */
    public function equal(Document $read, Node|array $expected, ?string $expectedPrint = null): bool
    {
        // C2-A-161: two trees with one fingerprint are equal.
        return $this->print($read) === ($expectedPrint ?? $this->fingerprint($expected));
    }

    /**
     * The same normalized fingerprint for a readonly node or a legacy decoded node.
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<string, mixed> $expected
     */
    public function fingerprint(Node|array $expected): string
    {
        return $expected instanceof Node ? $this->prints->printNode($expected) : TreeEquality::fingerprint($expected);
    }

    /**
     * `inspect()` of a candidate whose source was read already.
     *
     * @param array{
     *     source: string,
     *     text: array<int, int>,
     *     paths: array<int, string>,
     *     nodes: array<int, array{string, string, int, int}>
     * } $candidate
     * @param \MarkupCarve\Carve\Ast\Generated\Document $read `read()` of the candidate's source.
     * @param array<string, mixed> $expected
     * @param string|null $expectedPrint
     * @param bool|null $equal `equal()` of the read, when the caller has it.
     * @param bool $lines Whether a round reports the plain lines of a container it opened (`notePlainLine()`).
     *
     * @return array{
     *     equal: bool,
     *     openers: array<string, array<int, true>>,
     *     moved: array<int, array{string, string, int, int, int}>,
     *     read: \MarkupCarve\Carve\Ast\Generated\Document
     * }
     */
    public function compare(
        array $candidate,
        Document $read,
        Node|array $expected,
        ?string $expectedPrint = null,
        ?bool $equal = null,
        bool $lines = false,
    ): array {
        $actual = [];
        $openers = [];
        $attached = [];
        $this->readNodes($read, $candidate, $actual, $openers, $expected, $lines, $attached);
        $moved = [];
        foreach ($candidate['nodes'] as [$path, $type, $start, $end]) {
            $key = $type . "\0" . $start;
            $readEnd = $actual[$key] ?? null;
            if ($readEnd !== null && $readEnd !== $end) {
                $moved[] = [RepairTrace::unpackPath($path), $type, $start, $end, $readEnd];
                if ($readEnd > $end && isset($attached[$key])) {
                    $this->noteAttachedBlock($candidate, $expected, $end, $readEnd, $openers);
                }
            }
        }

        return [
            'equal' => $equal ?? $this->equal($read, $expected, $expectedPrint),
            'openers' => $openers,
            'moved' => $moved,
            'read' => $read,
        ];
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param array<string, true> $attached
     */
    private function noteAttached(Node $node, array &$attached): void
    {
        $pos = $this->pos($node);
        if ($pos !== null && $this->hasAttributes($node)) {
            $attached[$node->type()->value . "\0" . $pos->startOffset] = true;
        }
    }

    private function hasAttributes(Node $node): bool
    {
        $attrs = $node->attrs ?? null;

        return $attrs instanceof Attributes && ($attrs->id !== null || ($attrs->classes ?? []) !== [] || ($attrs->keyValues ?? []) !== []);
    }

    private function pos(Node $node): ?Position
    {
        $pos = $node->pos ?? null;

        return $pos instanceof Position ? $pos : null;
    }

    /**
     * C2-W-088: an attribute block the read attaches behind a node's closer, made of one text of the tree, opens on that
     * text (carve#6697).
     *
     * @param array{source: string, text: array<int, int>, paths: array<int, string>} $candidate
     * @param \MarkupCarve\Carve\Ast\Node|array<string, mixed> $expected
     * @param int $end Where the node's spelling ends in the candidate.
     * @param int $readEnd Where the read node ends.
     * @param array<string, array<int, true>> $openers
     */
    private function noteAttachedBlock(array $candidate, Node|array $expected, int $end, int $readEnd, array &$openers): void
    {
        $owner = ($candidate['source'][$end] ?? '') === '{' ? RepairTrace::owner($candidate, $end) : null;
        $last = $owner !== null ? RepairTrace::owner($candidate, $readEnd - 1) : null;
        if ($owner !== null && $last !== null && $last[0] === $owner[0] && !$this->readsIntoCloser($expected, $owner[0], $owner[1])) {
            $openers[$owner[0]][$owner[1]] = true;
        }
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Generated\Document $root
     * @param array{source: string, text: array<int, int>, paths: array<int, string>} $text
     * @param array<string, int> $actual
     * @param array<string, array<int, true>> $openers
     * @param \MarkupCarve\Carve\Ast\Node|array<string, mixed> $expected
     * @param bool $lines
     * @param array<string, true> $attached Set to the keys of `$actual` whose node holds attributes.
     */
    private function readNodes(
        Document $root,
        array $text,
        array &$actual,
        array &$openers,
        Node|array $expected,
        bool $lines,
        array &$attached = [],
    ): void {
        // Each node with the start of the innermost container the read opened on text of the tree, or null.
        $pending = [[$root, null]];
        while ($pending !== []) {
            [$node, $opened] = array_pop($pending);
            $unexpected = $this->noteNode($node, $text, $actual, $openers, $expected);
            $this->noteAttached($node, $attached);
            if ($unexpected && !in_array($node->type(), self::BLOCK_CONTAINERS, true)) {
                // An inline construct consumes its source. A block container still exposes its nested
                // openers to the same kind round.
                continue;
            }
            if ($unexpected) {
                $opened = $this->pos($node)?->startOffset;
            } elseif ($lines && $opened !== null && $node instanceof Paragraph) {
                $this->notePlainLine($node, $opened, $text, $openers);
            }
            foreach (array_reverse($this->children($node)) as $child) {
                $pending[] = [$child, $opened];
            }
            $caption = $node->caption ?? null;
            if ($caption instanceof Node) {
                $pending[] = [$caption, $opened];
            }
        }
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param array{source: string, text: array<int, int>, paths: array<int, string>} $text
     * @param array<string, int> $actual
     * @param array<string, array<int, true>> $openers
     * @param \MarkupCarve\Carve\Ast\Node|array<string, mixed> $expected
     */
    private function noteNode(Node $node, array $text, array &$actual, array &$openers, Node|array $expected): bool
    {
        $pos = $this->pos($node);
        if ($pos === null) {
            return false;
        }
        $type = $node->type();
        $start = $pos->startOffset;
        $actual[$type->value . "\0" . $start] = $pos->endOffset;
        if (in_array($type, self::KINDS_TEXT_PARAGRAPH_CELL_PARAGRAPH_LINE, true)) {
            return false;
        }
        $shift = $this->openerShift($node, $type) + $this->orderedShift($type, $text['source'], $start);
        $owner = RepairTrace::owner($text, $start + $shift);
        if ($owner === null && $shift > 0) {
            $owner = RepairTrace::owner($text, $start);
        }
        if ($owner !== null) {
            [$path, $offset] = $owner;
            if (!$this->readsIntoCloser($expected, $path, $offset)) {
                $openers[$path][$offset] = true;
            }

            return true;
        }

        return false;
    }

    /**
     * C2-W-092: a paragraph that starts below the opener line of a container the read opened inside the text starts a
     * block on its line too, so a punctuation mark that starts it is reported with the container's opener.
     *
     * @param \MarkupCarve\Carve\Ast\Generated\Paragraph $node
     * @param int $opened
     * @param array{source: string, text: array<int, int>, paths: array<int, string>} $text
     * @param array<string, array<int, true>> $openers
     */
    private function notePlainLine(Paragraph $node, int $opened, array $text, array &$openers): void
    {
        $start = $node->pos?->startOffset;
        $source = $text['source'];
        if ($start === null || $start <= $opened || !str_contains(substr($source, $opened, $start - $opened), "\n")) {
            return;
        }
        $owner = RepairTrace::owner($text, $start);
        if ($owner !== null && Text::isPunct($source[$start] ?? '')) {
            $openers[$owner[0]][$owner[1]] = true;
        }
    }

    /**
     * C2-W-125, case one, C2-W-088: the brace that ends the content of a braced node reads with the node's closing mark
     * as a braced opener, so the node reads on. That is a repair of the tree's own node, which reports no kind.
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<string, mixed> $tree
     * @param string $path
     * @param int $offset
     */
    private function readsIntoCloser(Node|array $tree, string $path, int $offset): bool
    {
        $cut = strrpos($path, '/children/');
        if ($cut === false) {
            return false;
        }
        $owner = $tree;
        foreach (explode('/', trim(substr($path, 0, $cut), '/')) as $key) {
            if ($key !== '' && $owner !== null) {
                $owner = $this->read->step($owner, $key);
            }
        }
        if (!$this->read->isAny($owner, self::CLOSING_MARK_NODES)) {
            return false;
        }
        $children = $this->read->childList($owner);
        $index = (int)substr($path, $cut + 10);
        $text = $children[$index] ?? null;
        $value = $this->read->is($text, NodeType::Text) ? $this->read->value($text) : '';

        return $index === count($children) - 1 && $offset === strlen($value) - 1 && $value[$offset] === '{';
    }

    /**
     * C2-W-088, C2-W-090: an ordered marker reports its delimiter, the line kind it is escaped at.
     *
     * @param \MarkupCarve\Carve\Ast\NodeType $type
     * @param string $source
     * @param int $start
     *
     * @return int
     */
    private function orderedShift(NodeType $type, string $source, int $start): int
    {
        if ($type !== NodeType::ListItem) {
            return 0;
        }
        $digits = strspn($source, '0123456789abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ', $start);

        return $digits > 0 && in_array($source[$start + $digits] ?? '', ['.', ')'], true) ? $digits : 0;
    }

    /**
     * Where in a reported node its opener takes the backslash, counted from its first character.
     */
    private function openerShift(Node $node, NodeType $type): int
    {
        // C2-W-125 case five: an inline footnote is kept from forming by its bracket, not its caret. C2-W-090: so is
        // an image whose bracket is text; one whose bracket opens a node takes the backslash on its `!`.
        // C2-W-090, C2-W-099: a literal or a math span takes the backslash on its backtick, behind its sigils, and a
        // hyphen run before its second hyphen.
        return match ($type) {
            NodeType::InlineFootnote, NodeType::Image, NodeType::LiteralInline => 1,
            NodeType::SmartPunctuation => (int)($node instanceof SmartPunctuation && in_array($node->kind, ['en_dash', 'em_dash'], true)),
            NodeType::Math => $node instanceof Math && $node->display ? 2 : 1,
            default => 0,
        };
    }
}
