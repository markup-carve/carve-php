<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use Closure;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Json\TreeEncoder;
use MarkupCarve\Carve\Json\TreeEquality;
use MarkupCarve\Carve\Node;

/**
 * One positioned read-back of a bare writer candidate (C2-W-088 and C2-W-090).
 *
 * @internal
 */
final class CompareSession
{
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

    public function __construct(private TextWriteContext $text)
    {
    }

    /**
     * The inline nodes that close with a mark, not a bracket.
     *
     * @var array<int, string>
     */
    private const CLOSING_MARK_NODES = [
        'superscript', 'subscript', 'emphasis', 'strong', 'underline', 'strike', 'highlight', 'insert', 'delete',
    ];

    /**
     * An unexpected block container can hide more unexpected openers in its descendants.
     *
     * @var array<string>
     */
    private const BLOCK_CONTAINERS = [
        'div',
        'admonition',
        'block_quote',
        'list',
        'list_item',
        'definition_list',
        'definition_description',
    ];

    /**
     * The source bytes the read-back memo keeps. A longer source is kept only where the caller reads it again, and
     * only the last one, so a long document holds at most one tree beside the writer's (carve#6413).
     *
     * @var int
     */
    private const MEMO_BYTES = 65536;

    /**
     * @var array{string, array<string, mixed>}|null A read-back `pin()` keeps past the memo's budget.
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
     * @var array<array-key, array<string, mixed>>|null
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
     * @var array<string, array<string, mixed>>|null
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
     *     read: array<string, mixed>
     * }
     */
    public function inspect(array $candidate, array $expected, array $options = [], ?string $expectedPrint = null): array
    {
        return $this->compare($candidate, $this->read($candidate['source'], $options), $expected, $expectedPrint);
    }

    /**
     * The read-back of a source, in the form `compare()` takes.
     *
     * @param string $source
     * @param array<string, mixed> $options
     * @param bool $keep Keep the read-back of a long source too, which the caller reads again.
     *
     * @return array<string, mixed>
     */
    public function read(string $source, array $options = [], bool $keep = false): array
    {
        $scope = is_array($options['scope'] ?? null) ? $options['scope'] : null;
        $memo = !isset($options['extensions']) && $scope === null && $this->memo !== null;
        $known = $memo ? $this->known($source) : null;
        if ($known !== null) {
            return $known;
        }
        $unscoped = $this->unscopedRead($source, $options, $scope);
        if ($unscoped !== null) {
            return $unscoped;
        }
        $parseOptions = isset($options['extensions']) ? ['extensions' => $options['extensions']] : [];

        $parsed = $this->parse($source, $parseOptions, $scope);
        HeapPages::release();
        $tree = TreeEncoder::decodedWithOffsets($parsed, $source);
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
     * @param array<mixed>|null $scope
     *
     * @return array<string, mixed>|null
     */
    private function unscopedRead(string $source, array $options, ?array $scope): ?array
    {
        if (
            $scope === null || $this->memo === null || isset($options['extensions'])
            || ($scope['linkKeys'] ?? []) !== [] || ($scope['abbreviations'] ?? []) !== []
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
     *
     * @param array<string, mixed> $tree
     */
    private function definesScope(array $tree): bool
    {
        $pending = [$tree];
        while (($node = array_pop($pending)) !== null) {
            $type = $node['type'] ?? null;
            if ($type === 'link_reference_definition' || $type === 'abbreviation_def') {
                return true;
            }
            foreach (is_array($node['children'] ?? null) ? $node['children'] : [] as $child) {
                if (is_array($child)) {
                    $pending[] = $child;
                }
            }
        }

        return false;
    }

    /**
     * Adds a read-back as the newest; the oldest go until the short sources fit `MEMO_BYTES`, and only the newest long
     * source stays.
     *
     * @param string $source
     * @param array<string, mixed> $tree
     */
    private function remember(string $source, array $tree): void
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
     *
     * @return array<string, mixed>|null
     */
    private function known(string $source): ?array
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
     *
     * @param string $source
     * @param array<string, mixed> $options
     * @param array<mixed>|null $scope
     *
     * @return \MarkupCarve\Carve\Node
     */
    private function parse(string $source, array $options, ?array $scope): Node
    {
        if ($scope === null) {
            return Engine::parse($source, $options);
        }

        if (($scope['folded'] ?? false) === true) {
            /** @var array<string, true> $keys */
            $keys = $scope['linkKeys'];
            /** @var array<string, string> $terms */
            $terms = $scope['abbreviations'];
            ReadScope::$scope = [$keys, $terms, true];
        } else {
            ReadScope::$scope = [$this->keys($scope['linkKeys'] ?? null), $this->terms($scope['abbreviations'] ?? null)];
        }
        try {
            return Engine::parse($source, $options);
        } finally {
            ReadScope::$scope = null;
        }
    }

    /**
     * @return array<string, true>
     */
    private function keys(mixed $keys): array
    {
        $out = [];
        foreach (is_array($keys) ? $keys : [] as $key => $on) {
            if ($on === true) {
                $out[(string)$key] = true;
            }
        }

        return $out;
    }

    /**
     * @return array<string, string>
     */
    private function terms(mixed $terms): array
    {
        $out = [];
        foreach (is_array($terms) ? $terms : [] as $term => $expansion) {
            if (is_string($expansion)) {
                $out[(string)$term] = $expansion;
            }
        }

        return $out;
    }

    /**
     * @param string $source
@param array<string, mixed> $tree
     */
    private function keepTree(string $source, array $tree): void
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
     * @param array<string, mixed> $read
     * @param array<string, mixed> $expected
     * @param string|null $expectedPrint
     */
    public function equal(array $read, array $expected, ?string $expectedPrint = null): bool
    {
        return $expectedPrint === null
            ? TreeEquality::equal($expected, $read)
            : TreeEquality::fingerprint($read) === $expectedPrint;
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
     * @param array<string, mixed> $read `read()` of the candidate's source.
     * @param array<string, mixed> $expected
     * @param string|null $expectedPrint
     * @param bool|null $equal `equal()` of the read, when the caller has it.
     * @param bool $lines Whether a round reports the plain lines of a container it opened (`notePlainLine()`).
     *
     * @return array{
     *     equal: bool,
     *     openers: array<string, array<int, true>>,
     *     moved: array<int, array{string, string, int, int, int}>,
     *     read: array<string, mixed>
     * }
     */
    public function compare(
        array $candidate,
        array $read,
        array $expected,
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
     * @param array<mixed> $node
     * @param array<string, true> $attached
     */
    private function noteAttached(array $node, array &$attached): void
    {
        $start = ($node['attrs'] ?? []) !== [] ? TreeEncoder::offsets($node['pos'] ?? null)[0] ?? null : null;
        if ($start !== null && is_string($node['type'] ?? null)) {
            $attached[$node['type'] . "\0" . $start] = true;
        }
    }

    /**
     * C2-W-088: an attribute block the read attaches behind a node's closer, made of one text of the tree, opens on that
     * text (carve#6697).
     *
     * @param array{source: string, text: array<int, int>, paths: array<int, string>} $candidate
     * @param array<string, mixed> $expected
     * @param int $end Where the node's spelling ends in the candidate.
     * @param int $readEnd Where the read node ends.
     * @param array<string, array<int, true>> $openers
     */
    private function noteAttachedBlock(array $candidate, array $expected, int $end, int $readEnd, array &$openers): void
    {
        $owner = ($candidate['source'][$end] ?? '') === '{' ? RepairTrace::owner($candidate, $end) : null;
        $last = $owner !== null ? RepairTrace::owner($candidate, $readEnd - 1) : null;
        if ($owner !== null && $last !== null && $last[0] === $owner[0] && !$this->readsIntoCloser($expected, $owner[0], $owner[1])) {
            $openers[$owner[0]][$owner[1]] = true;
        }
    }

    /**
     * @param array<string, mixed> $root
     * @param array{source: string, text: array<int, int>, paths: array<int, string>} $text
     * @param array<string, int> $actual
     * @param array<string, array<int, true>> $openers
     * @param array<string, mixed> $expected
     * @param bool $lines
     * @param array<string, true> $attached Set to the keys of `$actual` whose node holds attributes.
     */
    private function readNodes(
        array $root,
        array $text,
        array &$actual,
        array &$openers,
        array $expected,
        bool $lines,
        array &$attached = [],
    ): void {
        // Each node with the start of the innermost container the read opened on text of the tree, or null.
        $pending = [[$root, null]];
        while ($pending !== []) {
            [$node, $opened] = array_pop($pending);
            if (!is_array($node)) {
                continue;
            }
            $unexpected = $this->noteNode($node, $text, $actual, $openers, $expected);
            $this->noteAttached($node, $attached);
            if ($unexpected && !in_array($node['type'] ?? '', self::BLOCK_CONTAINERS, true)) {
                // An inline construct consumes its source. A block container still exposes its nested
                // openers to the same kind round.
                continue;
            }
            if ($unexpected) {
                $opened = TreeEncoder::offsets($node['pos'] ?? null)[0] ?? null;
            } elseif ($lines && $opened !== null && ($node['type'] ?? '') === 'paragraph') {
                $this->notePlainLine($node, $opened, $text, $openers);
            }
            foreach (array_reverse(is_array($node['children'] ?? null) ? $node['children'] : []) as $child) {
                $pending[] = [$child, $opened];
            }
            if (is_array($node['caption'] ?? null)) {
                $pending[] = [$node['caption'], $opened];
            }
        }
    }

    /**
     * @param array<mixed> $node
     * @param array{source: string, text: array<int, int>, paths: array<int, string>} $text
     * @param array<string, int> $actual
     * @param array<string, array<int, true>> $openers
     * @param array<string, mixed> $expected
     */
    private function noteNode(array $node, array $text, array &$actual, array &$openers, array $expected): bool
    {
        $pos = TreeEncoder::offsets($node['pos'] ?? null);
        if ($pos === null) {
            return false;
        }
        $type = is_string($node['type'] ?? null) ? $node['type'] : '';
        [$start, $end] = $pos;
        $actual[$type . "\0" . $start] = $end;
        if (in_array($type, ['text', 'paragraph', 'cell_paragraph', 'line'], true)) {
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
     * @param array<mixed> $node
     * @param int $opened
     * @param array{source: string, text: array<int, int>, paths: array<int, string>} $text
     * @param array<string, array<int, true>> $openers
     */
    private function notePlainLine(array $node, int $opened, array $text, array &$openers): void
    {
        $start = TreeEncoder::offsets($node['pos'] ?? null)[0] ?? null;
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
     * @param array<string, mixed> $tree
     * @param string $path
     * @param int $offset
     */
    private function readsIntoCloser(array $tree, string $path, int $offset): bool
    {
        $cut = strrpos($path, '/children/');
        if ($cut === false) {
            return false;
        }
        $owner = $tree;
        foreach (explode('/', trim(substr($path, 0, $cut), '/')) as $key) {
            if ($key === '') {
                continue;
            }
            $owner = is_array($owner) ? ($owner[ctype_digit($key) ? (int)$key : $key] ?? null) : null;
        }
        if (!is_array($owner) || !in_array($owner['type'] ?? '', self::CLOSING_MARK_NODES, true)) {
            return false;
        }
        $children = is_array($owner['children'] ?? null) ? $owner['children'] : [];
        $index = (int)substr($path, $cut + 10);
        $text = $children[$index] ?? null;
        $value = is_array($text) && ($text['type'] ?? '') === 'text' && is_string($text['value'] ?? null) ? $text['value'] : '';

        return $index === count($children) - 1 && $offset === strlen($value) - 1 && $value[$offset] === '{';
    }

    /**
     * C2-W-088, C2-W-090: an ordered marker reports its delimiter, the line kind it is escaped at.
     *
     * @param string $type
     * @param string $source
     * @param int $start
     *
     * @return int
     */
    private function orderedShift(string $type, string $source, int $start): int
    {
        if ($type !== 'list_item') {
            return 0;
        }
        $digits = strspn($source, '0123456789abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ', $start);

        return $digits > 0 && in_array($source[$start + $digits] ?? '', ['.', ')'], true) ? $digits : 0;
    }

    /**
     * Where in a reported node its opener takes the backslash, counted from its first character.
     *
     * @param array<mixed> $node
     * @param string $type
     */
    private function openerShift(array $node, string $type): int
    {
        // C2-W-125 case five: an inline footnote is kept from forming by its bracket, not its caret. C2-W-090: so is
        // an image whose bracket is text; one whose bracket opens a node takes the backslash on its `!`.
        // C2-W-090, C2-W-099: a literal or a math span takes the backslash on its backtick, behind its sigils, and a
        // hyphen run before its second hyphen.
        return match ($type) {
            'inline_footnote', 'image', 'literal_inline' => 1,
            'smart_punctuation' => (int)in_array($node['kind'] ?? '', ['en_dash', 'em_dash'], true),
            'math' => ($node['display'] ?? false) === true ? 2 : 1,
            default => 0,
        };
    }
}
