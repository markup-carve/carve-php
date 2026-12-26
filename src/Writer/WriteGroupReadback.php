<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use Closure;
use MarkupCarve\Carve\Ast\AstVersion;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\RecordCode;
use MarkupCarve\Carve\Diagnostics\Severity;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Generated\WriterPositions as Position;
use MarkupCarve\Carve\Json\CarveTreeError;
use MarkupCarve\Carve\Json\DeepJson;
use MarkupCarve\Carve\Json\TreeEquality;
use MarkupCarve\Carve\Json\TreeReader;
use MarkupCarve\Carve\Json\TypedTree;
use MarkupCarve\Carve\Layout\Layout;
use MarkupCarve\Carve\Layout\LayoutNode;
use MarkupCarve\Carve\Layout\LayoutWrap;
use MarkupCarve\Carve\Writer\Check\GroupSource;
use MarkupCarve\Carve\Writer\Check\TreeGroupWriter;

/**
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 * @phpstan-import-type GroupRange from \MarkupCarve\Carve\Writer\WriteSession
 * @phpstan-import-type BareRead from \MarkupCarve\Carve\Writer\WriteSession
 * @phpstan-import-type MarkedCandidate from \MarkupCarve\Carve\Writer\WriteSession
 * @phpstan-import-type MarkedBare from \MarkupCarve\Carve\Writer\WriteSession
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 * @internal
 */
trait WriteGroupReadback
{
    /**
     * The groups a group check writes: the risky ones, and those the parse or resolve stage of the risky ones may
     * read; null where none is risky or they hold more than two thirds of the source. With them the old to new child
     * index of the kept children, and the child span of each kept group.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $children
     * @param array<int, array{int, int, int, int, bool}> $groups
     * @param string $source The bytes of the local write.
     *
     * @return array{array<int, true>, array<int, true>, array<int, int>, array<int, array{int, int}>}|null
     */
    private function keptGroups(array $children, array $groups, string $source): ?array
    {
        $groupOf = [];
        $keep = [];
        $risky = [];
        foreach ($groups as $g => [$first, $last, $start, $end, $undecided]) {
            // An escape can be a local guess. Only the group's own pass can confirm it.
            $risk = $undecided || str_contains(substr($source, $start, $end - $start), '\\');
            $plain = true;
            for ($i = $first; $i <= $last; $i++) {
                $groupOf[$i] = $g;
                $child = $children[$i] ?? null;
                $risk = $risk || (($child instanceof Node) && $this->nodeHasRoundRisk($child, false, false));
                $plain = $plain && ($child instanceof Node) && $this->plain($child);
            }
            $risky += $risk ? [$g => true] : [];
            $keep += $risk || !$plain ? [$g => true] : [];
        }
        $keptBytes = 0;
        foreach (array_keys($keep) as $g) {
            $keptBytes += $groups[$g][3] - $groups[$g][2];
        }
        // The check of the kept groups and one read-back of the join cost less than the whole check (two writes and
        // a parse) only while the kept groups are at most two thirds of the source.
        if ($risky === [] || count($keep) === count($groups) || 3 * $keptBytes > 2 * strlen($source)) {
            return null;
        }
        $map = [];
        foreach ($children as $i => $child) {
            // A child that writes nothing is in no group; it stays where the parse may read it.
            if (
                isset($groupOf[$i]) ? isset($keep[$groupOf[$i]])
                : !$this->plain($child)
            ) {
                $map[$i] = count($map);
            }
        }
        $expected = [];
        foreach (array_keys($keep) as $g) {
            $expected[] = [$map[$groups[$g][0]], $map[$groups[$g][1]]];
        }

        return [$keep, $risky, $map, $expected];
    }

    /**
     * @param array<int, array{int, int, int, int, bool}> $ranges
     *
     * @return array<int, array{int, int}>
     */
    private function spans(array $ranges): array
    {
        return array_map(fn (array $r): array => [$r[0], $r[1]], $ranges);
    }

    /**
     * `withPrunedNoteCarets()` of a write that reads back as the trimmed tree, null where it does not.
     *
     * @param \MarkupCarve\Carve\Writer\WriteResult $result
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, mixed> $options
     * @param string|null $parsed
     */
    private function readBackResult(WriteResult $result, Node $tree, ?Layout $layout, array $options, ?string $parsed): ?WriteResult
    {
        if ($this->notePrunable($result->source) || str_contains($result->source, '\\[^]')) {
            $print = $this->trimmedPrint($tree, $layout, $options);

            return $this->readsBack($result->source, $print, $options)
                ? $this->withPrunedNoteCarets($result, $print, $options, $parsed)
                : null;
        }
        // Nothing to prune needs no fingerprint: the read-back and the trimmed tree are compared in one walk (carve-php#5965).
        $removed = [];
        $trimmed = $this->text->trimmedTrees->of($tree, $this->tableFormats($layout, $options), $removed);
        $read = $this->compare->tree($this->compare->memoActive() && !isset($options['extensions'])
            ? $this->compare->read($result->source, $options)
            : $this->compare->unpositioned($result->source, $options));

        return TreeEquality::same($read, $trimmed) ? $result : null;
    }

    /**
     * The fingerprint a read-back is compared with (C2-W-151).
     *
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, DecodedValue> $options
     */
    private function trimmedTree(Node $tree, ?Layout $layout, array $options): Node
    {
        $removed = [];

        return $this->text->trimmedTrees->of($tree, $this->tableFormats($layout, $options), $removed);
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, mixed> $options
     */
    private function trimmedPrint(Node $tree, ?Layout $layout, array $options): string
    {
        if ($this->lossTarget !== null && $this->lossTarget[0] === $tree) {
            return $this->lossTarget[1];
        }
        $formats = $this->tableFormats($layout, $options);
        foreach ($this->trimmedPrints ?? [] as [$known, $knownFormats, $print]) {
            if ($known === $tree && $knownFormats === $formats) {
                return $print;
            }
        }
        $removed = [];
        $trimmed = $this->text->trimmedTrees->of($tree, $formats, $removed);
        $print = $this->compare->fingerprint($trimmed);
        if ($this->trimmedPrints !== null) {
            $entry = [$tree, $formats, $print, $trimmed === $tree];
            $this->trimmedPrints = [$entry, ...array_slice($this->trimmedPrints, 0, self::TRIMMED_PRINTS - 1)];
        }

        return $print;
    }

    /**
     * Runs `$write` with each of its writes recorded, and returns its result with the records.
     *
     * @template T
     *
     * @param \Closure(): T $write
     * @param bool $inGroups Whether the writes are those of `checkedGroups()`.
     *
     * @return array{T, array<int, array{string, array<int, array{int, int, int, int, bool}>|null}>}
     */
    private function recording(Closure $write, bool $inGroups): array
    {
        $captured = $this->captured;
        $outer = $this->inGroups;
        $this->captured = [];
        $this->inGroups = $inGroups;
        try {
            $result = $write();

            return [$result, $this->records()];
        } finally {
            $this->captured = $captured;
            $this->inGroups = $outer;
        }
    }

    /**
     * @return array<int, array{string, array<int, array{int, int, int, int, bool}>|null}>
     */
    private function records(): array
    {
        return $this->captured ?? [];
    }

    /**
     * Whether a block, with everything in it, is of the `PLAIN` types and carries no id, caption or note key.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     */
    private function plain(Node $node): bool
    {
        return $this->readonlyPlain($node);
    }

    /**
     * `plain()` of a readonly node.
     */
    private function readonlyPlain(Node $node): bool
    {
        if (
            !isset(self::PLAIN[$node->type()->value]) || isset($node->caption)
            || isset($node->longDescription) || (isset($node->key) && ($node->namespace ?? null) === 'footnote')
            || $this->nodeRead->hasId($node)
        ) {
            return false;
        }
        /** @var array<int, \MarkupCarve\Carve\Ast\Node> $children */
        $children = $node->children ?? [];
        foreach ($children as $child) {
            if (!$this->readonlyPlain($child)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The layout of a document of the top-level children of `$map`, renumbered to their new index.
     *
     * @param \MarkupCarve\Carve\Layout\Layout $layout
     * @param array<int, int> $map
     *
     * @return \MarkupCarve\Carve\Layout\Layout
     */
    public function groupLayout(Layout $layout, array $map): Layout
    {
        return $this->remapRoot($layout, $map);
    }

    /**
     * The layout of a document that holds only the nodes below `$roots`, at the paths these name.
     *
     * @param \MarkupCarve\Carve\Layout\Layout $layout
     * @param list<\MarkupCarve\Carve\Layout\LayoutNode> $entries The entries of `$layout` to keep.
     * @param array<string, string|null> $roots
     */
    public function rebasedLayout(Layout $layout, array $entries, array $roots): Layout
    {
        $map = static fn (string $path): ?string => str_starts_with($path, '/children/')
            ? TreeGroupWriter::rebased($path, $roots) : $path;
        $nodes = array_map(fn (LayoutNode $entry): ?LayoutNode => $this->remappedEntry($entry, $map), $entries);

        return $layout->withNodes(array_values(array_filter($nodes)));
    }

    /**
     * The layout of a document of the top-level children of `$map`, renumbered to their new index.
     *
     * @param \MarkupCarve\Carve\Layout\Layout $layout
     * @param array<int, int> $map
     *
     * @return \MarkupCarve\Carve\Layout\Layout
     */
    private function remapRoot(Layout $layout, array $map): Layout
    {
        $nodes = [];
        foreach ($layout->nodes as $entry) {
            $moved = $this->remappedEntry($entry, $this->rootMap($map));
            if ($moved !== null) {
                $nodes[] = $moved;
            }
        }

        return $layout->withNodes($nodes);
    }

    /**
     * `rootIndex()` for `isolatedBlock()`, built once per tree.
     *
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     *
     * @return array{array<int, \MarkupCarve\Carve\Layout\LayoutNode>, array<int, array<array{int, int}>>, array<int>}
     */
    public function layoutIndex(?Layout $layout): array
    {
        return $this->rootIndex($layout);
    }

    /**
     * Top-level child `$index` as a document of its own, at index 0, followed by the link definitions of the tree when
     * it holds a reference: its tree and layout. The C2-W-125 retest reads it instead of the whole document.
     *
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array{array<int, \MarkupCarve\Carve\Layout\LayoutNode>, array<int, array<array{int, int}>>, array<int>} $index `layoutIndex()`
     * @param int $child
     *
     * @return array{\MarkupCarve\Carve\Ast\Node, \MarkupCarve\Carve\Layout\Layout|null}
     */
    public function isolatedBlock(Node $tree, ?Layout $layout, array $index, int $child): array
    {
        $children = $this->nodeRead->childList($tree);
        $map = [$child => 0];
        if (str_contains(json_encode($children[$child] ?? null, 0, DeepJson::DEPTH) ?: '', '"key"')) {
            foreach ($children as $i => $node) {
                if ($this->nodeRead->is($node, NodeType::LinkReferenceDefinition) && $i !== $child) {
                    $map[$i] = count($map);
                }
            }
        }
        $blocks = [];
        foreach ($map as $i => $_) {
            $blocks[] = $children[$i];
        }
        $sub = $this->nodeRead->withChildren($tree, $blocks);

        return [$sub, $layout === null ? null : $this->isolatedLayout($layout, $index, $map)];
    }

    /**
     * The layout entries of the top-level children in `$map`, their paths renumbered by it.
     *
     * @param \MarkupCarve\Carve\Layout\Layout $layout
     * @param array{array<int, \MarkupCarve\Carve\Layout\LayoutNode>, array<int, array<array{int, int}>>, array<int>} $index
     * @param array<int, int> $map
     *
     * @return \MarkupCarve\Carve\Layout\Layout
     */
    private function isolatedLayout(Layout $layout, array $index, array $map): Layout
    {
        [$entries, $byFirst, $picked] = $index;
        foreach ($map as $i => $_) {
            foreach ($byFirst[$i] ?? [] as [$e, $high]) {
                if ($high === $i || isset($map[$high])) {
                    $picked[] = $e;
                }
            }
        }
        sort($picked);
        $rootMap = $this->rootMap($map);
        $nodes = [];
        foreach ($picked as $e) {
            $moved = $this->remappedEntry($entries[$e], $rootMap);
            if ($moved !== null) {
                $nodes[] = $moved;
            }
        }

        return $layout->withNodes($nodes);
    }

    /**
     * The layout entries in order, and for `remapRange()` the entries by the first top-level child their paths name,
     * each with the last; entries that name none stay in every range. Built once, so the groups do not each walk the
     * whole layout.
     *
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     *
     * @return array{array<int, \MarkupCarve\Carve\Layout\LayoutNode>, array<int, array<array{int, int}>>, array<int>}
     */
    private function rootIndex(?Layout $layout): array
    {
        $entries = $layout === null ? [] : array_values($layout->nodes);
        $byFirst = [];
        $always = [];
        foreach ($entries as $e => $entry) {
            $low = PHP_INT_MAX;
            $high = -1;
            foreach ([$entry->path, ...array_map(static fn (LayoutWrap $wrap): string => $wrap->path, $entry->wraps ?? [])] as $path) {
                if (preg_match('~^/children/(\d+)(?=/|$)~', $path, $m) === 1) {
                    $low = min($low, (int)$m[1]);
                    $high = max($high, (int)$m[1]);
                }
            }
            if ($high < 0) {
                $always[] = $e;
            } else {
                $byFirst[$low][] = [$e, $high];
            }
        }

        return [$entries, $byFirst, $always];
    }

    /**
     * `remapRoot()` for the top-level children `$first` to `$last`, read from the index of `rootIndex()`.
     *
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array{array<int, \MarkupCarve\Carve\Layout\LayoutNode>, array<int, array<array{int, int}>>, array<int>} $index
     * @param int $first
     * @param int $last
     *
     * @return \MarkupCarve\Carve\Layout\Layout|null
     */
    private function remapRange(?Layout $layout, array $index, int $first, int $last): ?Layout
    {
        if ($layout === null) {
            return null;
        }
        [$entries, $byFirst, $picked] = $index;
        for ($i = $first; $i <= $last; $i++) {
            foreach ($byFirst[$i] ?? [] as [$e, $high]) {
                if ($high <= $last) {
                    $picked[] = $e;
                }
            }
        }
        sort($picked);
        $rootMap = $this->rootMap(array_flip(range($first, $last)));
        $nodes = [];
        foreach ($picked as $e) {
            // Every path of a picked entry names a child in the range.
            $nodes[] = $this->remappedEntry($entries[$e], $rootMap) ?? $entries[$e];
        }

        return $layout->withNodes($nodes);
    }

    /**
     * What the pass of the group with the blocks `$range` reads of the source, null without a layout.
     *
     * @param array{\MarkupCarve\Carve\Layout\Layout|null, \MarkupCarve\Carve\Layout\Layout|null} $layouts The layout and the
     *   one with the authored reference texts.
     * @param array<array{array<int, \MarkupCarve\Carve\Layout\LayoutNode>, array<int, array<array{int, int}>>, array<int>}> $indexes
     * @param array{int, int} $range
     * @param string|null $authored
     * @param array{int|null, int|null} $span
     */
    private function groupSource(array $layouts, array $indexes, array $range, ?string $authored, array $span): ?GroupSource
    {
        if ($layouts === [null, null]) {
            return null;
        }

        return new GroupSource(fn () => $this->groupEntries($layouts, $indexes, $range), $authored, $span);
    }

    /**
     * @param array{\MarkupCarve\Carve\Layout\Layout|null, \MarkupCarve\Carve\Layout\Layout|null} $layouts
     * @param array<array{array<int, \MarkupCarve\Carve\Layout\LayoutNode>, array<int, array<array{int, int}>>, array<int>}> $indexes
     * @param array{int, int} $range
     *
     * @return list<array<\MarkupCarve\Carve\Layout\LayoutNode>|null> The entries of the blocks `$range` in each layout.
     */
    private function groupEntries(array $layouts, array $indexes, array $range): array
    {
        $entries = [];
        foreach ($layouts as $at => $layout) {
            $entries[] = $this->remapRange($layout, $indexes[$at], ...$range)?->nodes;
        }

        return $entries;
    }

    /**
     * The entry with its path and the paths of its wraps mapped by `$map`; null where `$map` drops one.
     *
     * @param \MarkupCarve\Carve\Layout\LayoutNode $entry
     * @param \Closure(string): ?string $map
     *
     * @return \MarkupCarve\Carve\Layout\LayoutNode|null
     */
    private function remappedEntry(LayoutNode $entry, Closure $map): ?LayoutNode
    {
        $path = $map($entry->path);
        if ($path === null) {
            return null;
        }
        $wraps = $entry->wraps;
        if ($wraps === null) {
            return $path === $entry->path ? $entry : $entry->withPath($path);
        }
        foreach ($wraps as $i => $wrap) {
            $moved = $map($wrap->path);
            if ($moved === null) {
                return null;
            }
            $wraps[$i] = new LayoutWrap($wrap->line, $moved, $wrap->offset, $wrap->row, $wrap->col);
        }

        return $entry->withPath($path)->withWraps($wraps);
    }

    /**
     * A path renumbered by `$map` of top-level child indexes; null where it names a child left out.
     *
     * @param array<int, int> $map
     *
     * @return \Closure(string): ?string
     */
    private function rootMap(array $map): Closure
    {
        return static function (string $path) use ($map): ?string {
            if (preg_match('~^/children/(\d+)(?=/|$)~', $path, $m) !== 1) {
                return $path;
            }

            return isset($map[(int)$m[1]]) ? '/children/' . $map[(int)$m[1]] . substr($path, strlen($m[0])) : null;
        };
    }

    /**
     * The local form where the rounds stopped: kept where it reads as the tree, reported otherwise.
     *
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param \MarkupCarve\Carve\Writer\WriteResult $result
     * @param array<string, mixed> $options
     *
     * @return \MarkupCarve\Carve\Writer\WriteResult
     */
    private function unrepaired(Node $tree, WriteResult $result, array $options): WriteResult
    {
        // The legacy `doc` input has no current read-back tree to compare. Its nearest source keeps the reports that
        // the local write already made, without an extra refusal from a comparison across AST versions.
        $version = $this->nodeRead->string($tree, 'astVersion');
        if (!$this->nodeRead->is($tree, NodeType::Document) || $version !== AstVersion::CURRENT) {
            return $result;
        }
        $read = $this->compare->unpositioned($result->source, $options);
        if ($this->compare->equal($read, $tree)) {
            return $result;
        }

        return new WriteResult($result->source, [
            new Diagnostic(
                new RecordCode('writer-refused'),
                Severity::Warning,
                Channel::RenderLoss,
                'Writer repair stopped for this block group',
                '',
            ),
        ]);
    }

    /**
     * Whether a supplied tree compares with its read-back by C2-A-161.
     *
     * @param \MarkupCarve\Carve\Ast\Node $tree
     */
    private function comparable(Node $tree): bool
    {
        return $this->readsSupplied && $this->comparableShape($tree);
    }

    /**
     * `comparable()` without the read-back of supplied trees switched off.
     *
     * @param \MarkupCarve\Carve\Ast\Node $tree
     */
    private function comparableShape(Node $tree): bool
    {
        $version = $this->nodeRead->string($tree, 'astVersion');
        if (!$this->nodeRead->is($tree, NodeType::Document) || $version !== AstVersion::CURRENT) {
            return false;
        }
        $pending = [$tree];
        while (($node = array_pop($pending)) !== null) {
            if ($node instanceof Node) {
                if ($this->incomparable($node)) {
                    return false;
                }
                $this->hasBlockSources = $this->hasBlockSources || $node instanceof BlockExtension;
            }
            foreach ($node instanceof Node ? $this->nodeRead->walkedValues($node) : $node as $value) {
                if ($value instanceof Text) {
                    // A text has no nodes below it.
                    if ($value->data !== null) {
                        return false;
                    }
                } elseif ($value instanceof Node || is_array($value)) {
                    $pending[] = $value;
                }
            }
        }

        return true;
    }

    /**
     * Whether a node of the tree keeps `comparableShape()` from holding: an extension that is written as its fallback,
     * or a field without a spelling.
     */
    private function incomparable(Node $node): bool
    {
        return ($node instanceof InlineExtension && str_contains($node->name, Position::QUALIFIED_NAME_SEPARATOR)
                && !$this->readsRegistered($node))
            || ($node instanceof BlockExtension && $node->source === null) || isset($node->data);
    }

    /**
     * C2-X-049: whether a read-back gives the extension node itself, by the matcher the write registers.
     */
    private function readsRegistered(Node $node): bool
    {
        return $this->nodeRead->has($node, 'source')
            && $this->coreSources?->isRegistered($node) === true;
    }

    /**
     * Whether the tree passes the reader's checks. A parse fills the fields a tree that fails them may lack, as the
     * `alt` of an image, so its read-back is no proof of a misread. Asked only after a read-back differs: the check
     * costs about as much as the parse. The write's extensions implement the ones the tree requires (C2-A-018).
     *
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param array<string, mixed> $options
     */
    private function readerAccepts(Node $tree, array $options): bool
    {
        try {
            if ($tree instanceof Document) {
                $reader = array_intersect_key($options, ['extensions' => true, 'annotations' => true]);
                $supplied = $this->coreSources?->withoutRecords($tree) ?? $tree;
                TreeReader::check(TypedTree::json($supplied), Engine::readerOptions($reader));
            }
        } catch (CarveTreeError) {
            return false;
        }

        return true;
    }

    /**
     * C2-W-002: whether the source reads back as the blocks of the tree, as carve-js `readsBack` compares a group's
     * blocks; root fields have their own reports (C2-W-011).
     *
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param string $source
     * @param array<string, mixed> $options
     */
    private function readsBackAsTree(Node $tree, string $source, array $options): bool
    {
        $children = $this->nodeRead->childList($tree);
        if (!isset($options['extensions']) && $this->hasReadBack($tree, $source, $options)) {
            return true;
        }
        HeapPages::release();
        $readTree = $this->compare->unpositioned($source, $options);
        if ($tree instanceof Document) {
            $expected = new Document($this->asRead($tree, $readTree)->children, AstVersion::CURRENT);
            $actual = new Document($readTree->children, AstVersion::CURRENT);

            $same = $this->compare->prints()->proven($actual, $expected)
                || $this->compare->fingerprint($expected) === $this->compare->fingerprint($actual);
            // A core block that stands for an extension proves nothing about the title escapes of a claimed fence.
            $this->readBackAs = $same && !$this->hasBlockSources ? [$tree, $source] : $this->readBackAs;

            return $same;
        }
        $read = $this->nodeRead->childList($this->compare->withForms($readTree));
        if (count($read) !== count($children)) {
            return false;
        }
        foreach ($read as $at => $node) {
            if (!isset($children[$at]) || !$this->compare->readEquals($node, $children[$at])) {
                return false;
            }
        }

        return true;
    }

    /**
     * The tree with the core block that the read-back holds for each block extension (C2-X-023).
     *
     * @param \MarkupCarve\Carve\Ast\Node\Document $tree
     * @param \MarkupCarve\Carve\Ast\Node $read
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $entries
     */
    private function asRead(Document $tree, Node $read, array $entries = []): Document
    {
        return $this->hasBlockSources ? (new ReadExtensions($this->nodeRead))->in($tree, $read, $entries) : $tree;
    }

    /**
     * Whether `readsBack()` compared this source with the print of `$tree` already. A read-back of a round spells table
     * cells in its own form, and a tree that lost line-end blanks was not compared as supplied.
     *
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param string $source
     * @param array<string, mixed> $options
     */
    private function hasReadBack(Node $tree, string $source, array $options): bool
    {
        $read = $this->readPrints[$source] ?? null;
        if ($read === null || $read[2] || isset($options['scope'])) {
            return false;
        }
        foreach ($this->trimmedPrints ?? [] as [$known, , $print, $whole]) {
            if ($whole && $print === $read[0] && $known === $tree) {
                return true;
            }
        }

        return false;
    }

    /**
     * The last supplied tree a source was read back or certified as, nothing trimmed, and that source.
     *
     * @var array{\MarkupCarve\Carve\Ast\Node, string}|null
     */
    private ?array $readBackAs = null;

    /**
     * Whether this write has settled that `$written` reads back as the supplied tree. False says nothing.
     */
    private function provenReadback(Node $tree, WriteResult $written): bool
    {
        if ($written->diagnostics !== []) {
            return false;
        }
        if ($this->readBackAs !== null && $this->readBackAs[0] === $tree && $this->readBackAs[1] === $written->source) {
            return true;
        }
        $read = $this->readPrints[$written->source] ?? null;

        return $read !== null && $tree instanceof Document && $read[0] === $this->compare->print($tree);
    }

    /**
     * The local write and the escapes it placed, by text path; with `$conservative` every bracket the plan cannot
     * decide takes its backslash.
     *
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, mixed> $options
     * @param bool $conservative
     * @param bool $bareSigils With `$conservative`, a sigil glued to a node stays bare.
     *
     * @return array{
     *     \MarkupCarve\Carve\Writer\WriteResult,
     *     array<string, array<int, true>>,
     *     bool,
     *     array<string, array<int, true>>,
     *     array<string, array<int, true>>
     * } The result, its escapes, whether a bracket was left undecided, the escapes other than the glued braces of
     *     C2-W-125 case one, and the pair escapes of C2-W-146.
     */
    private function localWrite(Node $tree, ?Layout $layout, array $options, bool $conservative, bool $bareSigils = false): array
    {
        $this->text->recorded = [];
        $this->text->recordedDecided = [];
        $this->text->recordedPairs = [];
        $this->text->recordedOwn = [];
        $this->text->recordedSpelling = [];
        $this->text->unrecorded = false;
        $this->text->undecided = false;
        $this->text->caseFive = false;
        $this->text->gluedElsewhere = false;
        $this->text->closesFence = false;
        $this->text->cellTicks = false;
        $this->text->cellKinds = false;
        $this->text->conservative = $conservative;
        $this->text->bareSigils = $bareSigils;
        try {
            $result = $this->writeInternal($tree, $layout, $options, null);
            $this->cellTicks = $this->text->cellTicks;
            $this->cellKinds = $this->text->cellKinds;
            $this->localOwn = $this->text->recordedOwn;
            $this->localCaseFive = $this->text->caseFive;
            $this->localGluedElsewhere = $this->text->gluedElsewhere;
            $this->localClosesFence = $this->text->closesFence;
            $this->localSpelling = $this->text->spelling();

            return [$result, $this->text->recorded ?? [], $this->text->undecided, $this->text->recordedDecided, $this->text->recordedPairs];
        } finally {
            $this->text->recorded = null;
            $this->text->recordedDecided = [];
            $this->text->recordedPairs = [];
            $this->text->recordedOwn = [];
            $this->text->recordedSpelling = [];
            $this->text->unrecorded = false;
            $this->text->undecided = false;
            $this->text->caseFive = false;
            $this->text->gluedElsewhere = false;
            $this->text->closesFence = false;
            $this->text->conservative = false;
            $this->text->bareSigils = false;
        }
    }
}
