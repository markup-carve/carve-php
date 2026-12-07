<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use Closure;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\Severity;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Json\TreeEncoder;
use MarkupCarve\Carve\Json\TreeEquality;
use MarkupCarve\Carve\Json\TreeError;

/**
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
     * @param array<int, mixed> $children
     * @param array<int, array{int, int, int, int, bool}> $groups
     * @param int $length The bytes of the local write.
     *
     * @return array{array<int, true>, array<int, true>, array<int, int>, array<int, array{int, int}>}|null
     */
    private function keptGroups(array $children, array $groups, int $length): ?array
    {
        $groupOf = [];
        $keep = [];
        $risky = [];
        foreach ($groups as $g => [$first, $last, , , $undecided]) {
            $risk = $undecided;
            $plain = true;
            for ($i = $first; $i <= $last; $i++) {
                $groupOf[$i] = $g;
                $child = $children[$i] ?? null;
                $risk = $risk || (is_array($child) && $this->nodeHasRoundRisk($child, false, false));
                $plain = $plain && is_array($child) && $this->plain($child);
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
        if ($risky === [] || count($keep) === count($groups) || 3 * $keptBytes > 2 * $length) {
            return null;
        }
        $map = [];
        foreach ($children as $i => $child) {
            // A child that writes nothing is in no group; it stays where the parse may read it.
            if (isset($groupOf[$i]) ? isset($keep[$groupOf[$i]]) : !is_array($child) || !$this->plain($child)) {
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
     * @param array<string, mixed> $tree
     * @param array<DecodedValue>|null $layout
     * @param array<string, mixed> $options
     * @param string|null $parsed
     */
    private function readBackResult(WriteResult $result, array $tree, ?array $layout, array $options, ?string $parsed): ?WriteResult
    {
        if ($this->notePrunable($result->source) || str_contains($result->source, '\\[^]')) {
            $print = $this->trimmedPrint($tree, $layout, $options);

            return $this->readsBack($result->source, $print, $options)
                ? $this->withPrunedNoteCarets($result, $print, $options, $parsed)
                : null;
        }
        // Nothing to prune needs no fingerprint: the read-back and the trimmed tree are compared in one walk (carve-php#5965).
        $removed = [];
        $trimmed = LineEndBlanks::trimmed($tree, $this->tableFormats($layout, $options), $removed);
        if ($this->compare->memoActive() && !isset($options['extensions'])) {
            $read = $this->compare->tree($this->compare->read($result->source, $options));
        } elseif (!isset($options['extensions'])) {
            $read = $this->compare->tree($this->compare->unpositioned($result->source));
        } else {
            $read = TreeEncoder::decodedForWriter(Engine::parse($result->source, ['extensions' => $options['extensions']]), kinds: true);
        }

        return TreeEquality::same($read, $trimmed) ? $result : null;
    }

    /**
     * The fingerprint a read-back is compared with (C2-W-151).
     *
     * @param array<string, mixed> $tree
     * @param array<DecodedValue>|null $layout
     * @param array<string, mixed> $options
     */
    private function trimmedPrint(array $tree, ?array $layout, array $options): string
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
        $trimmed = LineEndBlanks::trimmed($tree, $formats, $removed);
        $print = TreeEquality::fingerprint($trimmed);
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
     * @param array<DecodedValue> $node
     */
    private function plain(array $node): bool
    {
        $type = $this->nodeRead->kind($node);
        $attrs = is_array($node['attrs'] ?? null) ? $node['attrs'] : [];
        if (
            !isset(self::PLAIN[$type->value ?? '']) || isset($attrs['id']) || $this->nodeRead->has($node, 'caption')
            || $this->nodeRead->has($node, 'longDescription')
            || ($this->nodeRead->has($node, 'key') && ($this->nodeRead->string($node, 'namespace')) === 'footnote')
        ) {
            return false;
        }
        foreach ($this->nodeRead->childList($node) as $child) {
            if (!is_array($child) || !$this->plain($child)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The layout of a group of top-level blocks written as a document of its own (`Check\TreeGroupWriter`).
     *
     * @internal
     *
     * @param array<DecodedValue> $layout
     * @param array<int, int> $map
     *
     * @return array<DecodedValue>|null
     */
    public function groupLayout(array $layout, array $map): ?array
    {
        return $this->remapRoot($layout, $map);
    }

    /**
     * The layout of a document of the top-level children of `$map`, renumbered to their new index.
     *
     * @param array<DecodedValue>|null $layout
     * @param array<int, int> $map
     *
     * @return array<DecodedValue>|null
     */
    private function remapRoot(?array $layout, array $map): ?array
    {
        if ($layout === null || !is_array($layout['nodes'] ?? null)) {
            return $layout;
        }
        $nodes = [];
        foreach ($layout['nodes'] as $entry) {
            if (!is_array($entry) || $this->remapPaths($entry, $map)) {
                $nodes[] = $entry;
            }
        }
        $layout['nodes'] = $nodes;

        return $layout;
    }

    /**
     * `rootIndex()` for `isolatedBlock()`, built once per tree.
     *
     * @param array<DecodedValue>|null $layout
     *
     * @return array{array<int, mixed>, array<int, array<array{int, int}>>, array<int>}
     */
    public function layoutIndex(?array $layout): array
    {
        return $this->rootIndex($layout);
    }

    /**
     * Top-level child `$index` as a document of its own, at index 0, followed by the link definitions of the tree when
     * it holds a reference: its tree and layout. The C2-W-125 retest reads it instead of the whole document.
     *
     * @param array<string, mixed> $tree
     * @param array<DecodedValue>|null $layout
     * @param array{array<int, mixed>, array<int, array<array{int, int}>>, array<int>} $index `layoutIndex()`
     * @param int $child
     *
     * @return array{array<string, mixed>, array<DecodedValue>|null}
     */
    public function isolatedBlock(array $tree, ?array $layout, array $index, int $child): array
    {
        $children = $this->nodeRead->childList($tree);
        $map = [$child => 0];
        if (str_contains(json_encode($children[$child] ?? null) ?: '', '"key"')) {
            foreach ($children as $i => $node) {
                if (is_array($node) && $this->nodeRead->is($node, NodeType::LinkReferenceDefinition) && $i !== $child) {
                    $map[$i] = count($map);
                }
            }
        }
        $sub = $tree;
        $sub['children'] = [];
        foreach ($map as $i => $_) {
            $sub['children'][] = $children[$i];
        }

        return [$sub, $this->isolatedLayout($layout, $index, $map)];
    }

    /**
     * The layout entries of the top-level children in `$map`, their paths renumbered by it.
     *
     * @param array<DecodedValue>|null $layout
     * @param array{array<int, mixed>, array<int, array<array{int, int}>>, array<int>} $index
     * @param array<int, int> $map
     *
     * @return array<DecodedValue>|null
     */
    private function isolatedLayout(?array $layout, array $index, array $map): ?array
    {
        if ($layout === null || !is_array($layout['nodes'] ?? null)) {
            return $layout;
        }
        [$entries, $byFirst, $picked] = $index;
        foreach ($map as $i => $_) {
            foreach ($byFirst[$i] ?? [] as [$e, $high]) {
                if ($high === $i || isset($map[$high])) {
                    $picked[] = $e;
                }
            }
        }
        sort($picked);
        $nodes = [];
        foreach ($picked as $e) {
            $entry = $entries[$e];
            if (!is_array($entry) || $this->remapPaths($entry, $map)) {
                $nodes[] = $entry;
            }
        }
        $layout['nodes'] = $nodes;

        return $layout;
    }

    /**
     * The layout entries in order, and for `remapRange()` the entries by the first top-level child their paths name,
     * each with the last; entries that name none stay in every range. Built once, so the groups do not each walk the
     * whole layout.
     *
     * @param array<DecodedValue>|null $layout
     *
     * @return array{array<int, mixed>, array<int, array<array{int, int}>>, array<int>}
     */
    private function rootIndex(?array $layout): array
    {
        $entries = is_array($layout['nodes'] ?? null) ? array_values($layout['nodes']) : [];
        $byFirst = [];
        $always = [];
        foreach ($entries as $e => $entry) {
            $low = PHP_INT_MAX;
            $high = -1;
            if (is_array($entry)) {
                $this->rootSpan($entry, $low, $high);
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
     * The lowest and highest top-level child index the paths of a layout entry name.
     *
     * @param array<DecodedValue> $entry
     * @param int $low
     * @param int $high
     */
    private function rootSpan(array $entry, int &$low, int &$high): void
    {
        foreach ($entry as $key => $value) {
            if (is_array($value)) {
                $this->rootSpan($value, $low, $high);
            } elseif ($key === 'path' && is_string($value) && preg_match('~^/children/(\d+)(?=/|$)~', $value, $m) === 1) {
                $low = min($low, (int)$m[1]);
                $high = max($high, (int)$m[1]);
            }
        }
    }

    /**
     * `remapRoot()` for the top-level children `$first` to `$last`, read from the index of `rootIndex()`.
     *
     * @param array<DecodedValue>|null $layout
     * @param array{array<int, mixed>, array<int, array<array{int, int}>>, array<int>} $index
     * @param int $first
     * @param int $last
     *
     * @return array<DecodedValue>|null
     */
    private function remapRange(?array $layout, array $index, int $first, int $last): ?array
    {
        if ($layout === null || !is_array($layout['nodes'] ?? null)) {
            return $layout;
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
        $map = array_flip(range($first, $last));
        $nodes = [];
        foreach ($picked as $e) {
            $entry = $entries[$e];
            if (is_array($entry)) {
                $this->remapPaths($entry, $map);
            }
            $nodes[] = $entry;
        }
        $layout['nodes'] = $nodes;

        return $layout;
    }

    /**
     * Renumbers every `path` in a layout entry, its wraps included; false where one names a child left out.
     *
     * @param array<DecodedValue> $entry
     * @param array<int, int> $map
     */
    private function remapPaths(array &$entry, array $map): bool
    {
        foreach ($entry as $key => &$value) {
            if (is_array($value)) {
                if (!$this->remapPaths($value, $map)) {
                    return false;
                }
            } elseif ($key === 'path' && is_string($value) && preg_match('~^/children/(\d+)(?=/|$)~', $value, $m) === 1) {
                if (!isset($map[(int)$m[1]])) {
                    return false;
                }
                $value = '/children/' . $map[(int)$m[1]] . substr($value, strlen($m[0]));
            }
        }
        unset($value);

        return true;
    }

    /**
     * The local form where the rounds stopped: kept where it reads as the tree, reported otherwise.
     *
     * @param array<string, mixed> $tree
     * @param \MarkupCarve\Carve\Writer\WriteResult $result
     * @param array<string, mixed> $options
     *
     * @return \MarkupCarve\Carve\Writer\WriteResult
     */
    private function unrepaired(array $tree, WriteResult $result, array $options): WriteResult
    {
        // The legacy `doc` input has no 2.0 read-back tree to compare. Its nearest source keeps the reports that
        // the local write already made, without an extra refusal from a comparison across AST versions.
        if (!$this->nodeRead->is($tree, NodeType::Document) || ($tree['astVersion'] ?? null) !== '2.0') {
            return $result;
        }
        if (isset($options['extensions'])) {
            $read = TreeEncoder::decodedForWriter(Engine::parse($result->source, ['extensions' => $options['extensions']]), kinds: true);
            $equal = TreeEquality::equal($tree, $read);
        } else {
            $equal = $this->compare->equal($this->compare->unpositioned($result->source), $tree);
        }
        if ($equal) {
            return $result;
        }

        return new WriteResult($result->source, [
            new Diagnostic('writer-refused', Severity::Warning, Channel::RenderLoss, 'Writer repair stopped for this block group', ''),
        ]);
    }

    /**
     * Whether a supplied tree compares with its read-back by C2-A-161: a 2.0 document without the rewrites the writer
     * may spell (carve-js `holdsRewrites`) or a span count it spells with marks (C2-W-145).
     *
     * @param array<string, mixed> $tree
     */
    private function comparable(array $tree): bool
    {
        return $this->readsSupplied && $this->comparableShape($tree);
    }

    /**
     * `comparable()` without the read-back of supplied trees switched off.
     *
     * @param array<string, mixed> $tree
     */
    private function comparableShape(array $tree): bool
    {
        if (!$this->nodeRead->is($tree, NodeType::Document) || ($tree['astVersion'] ?? null) !== '2.0') {
            return false;
        }
        $pending = [$tree];
        while (($node = array_pop($pending)) !== null) {
            $type = $this->nodeRead->kind($node);
            if (
                ($type === NodeType::InlineExtension && (
                    !is_string($node['name'] ?? null) || str_contains($node['name'], '.')
                    || isset($node['source']) || isset($node['version']) || isset($node['fallback'])
                )) || $type === NodeType::BlockExtension || is_array($node['data'] ?? null)
                || isset($node['colspan']) || isset($node['rowspan'])
            ) {
                return false;
            }
            foreach ($node as $value) {
                if (is_array($value)) {
                    $pending[] = $value;
                }
            }
        }

        return true;
    }

    /**
     * Whether the tree passes the reader's checks. A parse fills the fields a tree that fails them may lack, as the
     * `alt` of an image, so its read-back is no proof of a misread. Asked only after a read-back differs: the check
     * costs about as much as the parse. The write's extensions implement the ones the tree requires (C2-A-018).
     *
     * @param array<string, mixed> $tree
     * @param array<string, mixed> $options
     */
    private function readerAccepts(array $tree, array $options): bool
    {
        try {
            Engine::validateTree($tree, isset($options['extensions']) ? ['extensions' => $options['extensions']] : []);
        } catch (TreeError) {
            return false;
        }

        return true;
    }

    /**
     * C2-W-002: whether the source reads back as the blocks of the tree, as carve-js `readsBack` compares a group's
     * blocks; root fields have their own reports (C2-W-011).
     *
     * @param array<string, mixed> $tree
     * @param string $source
     * @param array<string, mixed> $options
     */
    private function readsBackAsTree(array $tree, string $source, array $options): bool
    {
        $children = $this->nodeRead->childList($tree);
        if (!isset($options['extensions']) && ($this->plainParagraph($children, $source) || $this->hasReadBack($tree, $source, $options))) {
            return true;
        }
        HeapPages::release();
        $read = (isset($options['extensions'])
            ? TreeEncoder::decodedForWriter(Engine::parse($source, ['extensions' => $options['extensions']]), kinds: true)
            : $this->compare->tree($this->compare->unpositioned($source)))['children'] ?? [];
        HeapPages::release();

        return $read === $children || TreeEquality::same($read, $children);
    }

    /**
     * Whether `readsBack()` compared this source with the print of `$tree` already. A read-back of a round spells table
     * cells in its own form, and a tree that lost line-end blanks was not compared as supplied.
     *
     * @param array<string, mixed> $tree
     * @param string $source
     * @param array<string, mixed> $options
     */
    private function hasReadBack(array $tree, string $source, array $options): bool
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
     * carve-js `plainLeaf`: whether the blocks are one paragraph of texts of plain words between soft breaks, and the
     * source is their values joined by line feeds. Such lines read back as that paragraph with no parse.
     *
     * @param array<DecodedValue> $blocks
     * @param string $source
     */
    private function plainParagraph(array $blocks, string $source): bool
    {
        $paragraph = $blocks[0] ?? null;
        if (
            count($blocks) !== 1 || !is_array($paragraph) || count($paragraph) !== 2
            || !$this->nodeRead->is($paragraph, NodeType::Paragraph) || $this->nodeRead->children($paragraph) === null
            || !array_is_list($this->nodeRead->children($paragraph)) || count($this->nodeRead->children($paragraph)) % 2 !== 1
        ) {
            return false;
        }
        $at = 0;
        foreach ($this->nodeRead->children($paragraph) as $index => $node) {
            if ($index % 2 === 1) {
                if ($node !== ['type' => NodeType::SoftBreak] || ($source[$at] ?? '') !== "\n") {
                    return false;
                }
                $at++;

                continue;
            }
            $value = is_array($node) ? $this->nodeRead->string($node, 'value') : null;
            if (
                !is_string($value) || count($node) !== 2 || !$this->nodeRead->is($node, NodeType::Text) || !$this->plainWords($value)
                || $at + strlen($value) >= strlen($source) || substr_compare($source, $value, $at, strlen($value)) !== 0
            ) {
                return false;
            }
            $at += strlen($value);
        }

        return strlen($source) === $at + 1 && $source[$at] === "\n";
    }

    /**
     * ASCII letters and digits with single spaces between them (carve-js `PLAIN_WORDS`).
     */
    private function plainWords(string $value): bool
    {
        return $value !== '' && strspn($value, self::PLAIN_CHARACTERS) === strlen($value) && $value[0] !== ' '
            && $value[-1] !== ' ' && !str_contains($value, '  ');
    }

    /**
     * The local write and the escapes it placed, by text path; with `$conservative` every bracket the plan cannot
     * decide takes its backslash.
     *
     * @param array<string, mixed> $tree
     * @param array<DecodedValue>|null $layout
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
    private function localWrite(array $tree, ?array $layout, array $options, bool $conservative, bool $bareSigils = false): array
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
