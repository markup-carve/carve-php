<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Generated\WriterDelimiters as Marks;
use MarkupCarve\Carve\Generated\WriterInline as Atom;
use MarkupCarve\Carve\Json\TreeEquality;
use MarkupCarve\Carve\Layout\Layout;

/**
 * @internal
 */
trait RepairPlannerRules2
{
    /**
     * @var array<\MarkupCarve\Carve\Ast\NodeType>
     */
    private const KINDS_SOFT_BREAK_HARD_BREAK = [NodeType::SoftBreak, NodeType::HardBreak];

    /**
     * The escapes by the top-level child they stand in, in their order.
     *
     * @return array<int, array<string, array<int, true>>>
     */
    private function escapesByChild(): array
    {
        $ofChild = [];
        foreach ($this->escapes as $path => $offsets) {
            if (preg_match('~^/children/(\d+)(?:/|$)~', (string)$path, $m) === 1) {
                $ofChild[(int)$m[1]][$path] = $offsets;
            }
        }

        return $ofChild;
    }

    /**
     * The escapes of an isolated block with the first subset of a leaf's logged escapes, fewest first, with which the
     * leaf reads back in place of the logged ones; unchanged where none does, null where the budget ran out.
     *
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, array<int, true>> $escapes
     * @param array<array{string, int}> $log
     * @param string $leaf
     * @param string $want The fingerprint of the leaf in the tree.
     *
     * @return array<string, array<int, true>>|null
     */
    private function retestedLeaf(Node $tree, ?Layout $layout, array $escapes, array $log, string $leaf, string $want): ?array
    {
        $current = $this->writer->bareSource($tree, $layout, $this->options, $escapes);
        if (!$this->charge($current)) {
            return null;
        }
        if (($this->writer->compare->parts($this->writer->compare->read($current, $this->options))[1][$leaf] ?? null) === $want) {
            return $escapes;
        }
        $base = $escapes;
        foreach ($log as [$path, $at]) {
            unset($base[$path][$at]);
            if (($base[$path] ?? null) === []) {
                unset($base[$path]);
            }
        }
        $subsets = range(0, (1 << count($log)) - 1);
        usort($subsets, static fn (int $x, int $y): int => [self::bitCount($x), $x] <=> [self::bitCount($y), $y]);
        foreach ($subsets as $subset) {
            $trial = $base;
            foreach ($log as $bit => [$path, $at]) {
                if (($subset & (1 << $bit)) !== 0) {
                    $trial[$path][$at] = true;
                }
            }
            $source = $this->writer->bareSource($tree, $layout, $this->options, $trial);
            if (!$this->charge($source)) {
                return null;
            }
            if (($this->writer->compare->parts($this->writer->compare->read($source, $this->options))[1][$leaf] ?? null) === $want) {
                return $trial;
            }
        }

        return $escapes;
    }

    private static function bitCount(int $value): int
    {
        $count = 0;
        for ($rest = $value; $rest !== 0; $rest &= $rest - 1) {
            $count++;
        }

        return $count;
    }

    /**
     * The candidate of the starting escapes and its `$this->writer->compare->inspect()`, when the caller already has them.
     *
     * @param array{
     *     source: string,
     *     text: array<int, int>,
     *     paths: array<int, string>,
     *     nodes: array<int, array{string, string, int, int}>,
     *     ranges: array<string, array{int, int}>
     * } $candidate
     * @param array{
     *     equal: bool,
     *     openers: array<string, array<int, true>>,
     *     moved: array<int, array{string, string, int, int, int}>,
     *     read: \MarkupCarve\Carve\Ast\Node\Document
     * } $comparison
     * @param array<string, string>|null $parts `readPrints()` of the read-back.
     * @param array<string, array<int, true>>|null $escapes The escapes the candidate was written with.
     */
    public function startFrom(array $candidate, array $comparison, ?array $parts = null, ?array $escapes = null): void
    {
        $this->first = [$candidate, $comparison];
        $this->readParts = $parts;
        $this->firstEscapes = $escapes;
    }

    /**
     * The local escapes with every potential opener of a reported kind in its leaf.
     *
     * @param \MarkupCarve\Carve\Writer\NodeRead $nodeRead
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param array<string, array<int, true>> $reported
     * @param array<string, array<int, true>> $localEscapes
     *
     * @return array<string, array<int, true>>
     */
    public static function expandedKindEscapes(NodeRead $nodeRead, Node $tree, array $reported, array $localEscapes): array
    {
        if ($reported === []) {
            return $localEscapes;
        }
        $expanded = $localEscapes;
        $order = [];
        $leafPaths = [];
        self::textLeaves($nodeRead, $tree, '', '', $order, $leafPaths);
        $leaves = [];
        foreach ($leafPaths as $text => $leaf) {
            $leaves[$leaf][] = $text;
        }
        $done = [];
        $escapedHash = [];
        foreach ($reported as $path => $positions) {
            $value = $nodeRead->string(self::nodeAt($tree, $path), 'value');
            if (!is_string($value)) {
                continue;
            }
            $leaf = $leafPaths[$path] ?? self::leafOfTree($nodeRead, $tree, $path);
            foreach ($positions as $at => $_) {
                self::expandReportedKind(
                    $nodeRead,
                    $tree,
                    $path,
                    $value,
                    $at,
                    $leaf,
                    $leaves[$leaf] ?? [],
                    $localEscapes,
                    $expanded,
                    $done,
                    $escapedHash,
                );
            }
        }

        return $expanded;
    }

    /**
     * @param \MarkupCarve\Carve\Writer\NodeRead $nodeRead
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param string $leaf
     * @param int $at
     * @param string $value
     * @param string $path
     * @param array<string> $texts
     * @param array<string, array<int, true>> $localEscapes
     * @param array<string, array<int, true>> $expanded
     * @param array<string, array<string, true>> $done
     * @param array<string, bool> $escapedHash
     */
    private static function expandReportedKind(
        NodeRead $nodeRead,
        Node $tree,
        string $path,
        string $value,
        int $at,
        string $leaf,
        array $texts,
        array $localEscapes,
        array &$expanded,
        array &$done,
        array &$escapedHash,
    ): void {
        $kind = self::kindAt($value, $at);
        if ($kind === null) {
            return;
        }
        if ($kind === Tables::SMART_SOURCES['en_dash']) {
            self::addSingleDash($expanded, $path, $at, $value);

            return;
        }
        $expanded[$path][$at] = true;
        // A line kind has its own column rule. The inline `#` kind is the one whose further runs can stand
        // inside another mark, and a text `[` outside a bracketed node reports the kind `[` (C2-W-088, C2-W-094).
        if ($kind !== Atom::TAG && $kind !== Marks::EDITORIAL_OPEN) {
            if ($kind === Atom::OPEN && BracketKind::expands($nodeRead, $tree, $path, $value, $at)) {
                self::expandKindInLeaf($nodeRead, $tree, $texts, $leaf, $kind, $expanded, $done);
            }

            return;
        }
        // C2-W-088: a reported `#` before a space or the line end opens no tag, so it is the line kind of a
        // heading, whose potential openers are the starts of the leaf's lines.
        if ($kind === Atom::TAG && preg_match('/\G' . Atom::TAG . '+(?:[ \t]|$)/m', $value, $m, 0, $at) === 1) {
            self::expandHeadingLines($nodeRead, $tree, $texts, $expanded);

            return;
        }
        $hashRound = $kind === Marks::EDITORIAL_OPEN
            && ($escapedHash[$leaf] ??= self::hasEscapedHash($nodeRead, $tree, $texts, $localEscapes));
        foreach ($hashRound ? [Marks::EDITORIAL_OPEN, Atom::TAG] : [$kind] as $roundKind) {
            self::expandKindInLeaf($nodeRead, $tree, $texts, $leaf, $roundKind, $expanded, $done);
        }
    }

    /**
     * @param \MarkupCarve\Carve\Writer\NodeRead $nodeRead
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param array<string> $texts
     * @param string $leaf
     * @param string $kind
     * @param array<string, array<int, true>> $expanded
     * @param array<string, array<string, true>> $done
     */
    private static function expandKindInLeaf(
        NodeRead $nodeRead,
        Node $tree,
        array $texts,
        string $leaf,
        string $kind,
        array &$expanded,
        array &$done,
    ): void {
        if (isset($done[$leaf][$kind])) {
            return;
        }
        $done[$leaf][$kind] = true;
        $edges = isset(Tables::BARE_DELIMITERS[$kind]) ? self::textEdges($nodeRead, $tree, $leaf) : [];
        foreach ($texts as $path) {
            $value = $nodeRead->string(self::nodeAt($tree, $path), 'value');
            if (!is_string($value)) {
                continue;
            }
            foreach (self::kindOffsets($kind, $value, $edges[$path] ?? null) as $at) {
                $expanded[$path][$at] = true;
            }
        }
    }

    /**
     * C2-W-088: the line kind `#`: each line of the leaf that starts with `#`, in a text that starts the leaf or follows
     * a break, or behind a line feed of a text.
     *
     * @param \MarkupCarve\Carve\Writer\NodeRead $nodeRead
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param array<string> $texts
     * @param array<string, array<int, true>> $expanded
     */
    private static function expandHeadingLines(NodeRead $nodeRead, Node $tree, array $texts, array &$expanded): void
    {
        foreach ($texts as $path) {
            $value = $nodeRead->string(self::nodeAt($tree, $path), 'value');
            if (!is_string($value)) {
                continue;
            }
            $cut = (int)strrpos($path, '/');
            $index = (int)substr($path, $cut + 1);
            $before = $index === 0 ? null : self::nodeAt($tree, substr($path, 0, $cut + 1) . ($index - 1));
            if (
                ($value[0] ?? '') === Atom::TAG && ($before === null
                || in_array($nodeRead->kind($before), self::KINDS_SOFT_BREAK_HARD_BREAK, true))
            ) {
                $expanded[$path][0] = true;
            }
            for ($at = strpos($value, "\n" . Atom::TAG); $at !== false; $at = strpos($value, "\n" . Atom::TAG, $at + 1)) {
                $expanded[$path][$at + 1] = true;
            }
        }
    }

    /**
     * @param \MarkupCarve\Carve\Writer\NodeRead $nodeRead
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param array<string> $texts
     * @param array<string, array<int, true>> $escapes
     */
    private static function hasEscapedHash(NodeRead $nodeRead, Node $tree, array $texts, array $escapes): bool
    {
        foreach ($texts as $path) {
            $value = $nodeRead->string(self::nodeAt($tree, $path), 'value');
            if (!is_string($value)) {
                continue;
            }
            foreach ($escapes[$path] ?? [] as $at => $_) {
                if (($value[$at] ?? '') === Atom::TAG) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param array<string, array<int, true>> $expanded
     * @param string $path
     * @param int $at
     * @param string $value
     */
    private static function addSingleDash(array &$expanded, string $path, int $at, string $value): void
    {
        if ($at === 0 && ($value[1] ?? '') !== Atom::HYPHEN) {
            $expanded[$path][$at] = true;
        }
    }

    /**
     * Whether every local text escape is on one of the characters being checked.
     *
     * @param \MarkupCarve\Carve\Writer\NodeRead $nodeRead
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param array<string, array<int, true>> $escapes
     * @param string $characters
     */
    public static function escapesOnly(NodeRead $nodeRead, Node $tree, array $escapes, string $characters): bool
    {
        if ($escapes === []) {
            return false;
        }
        foreach ($escapes as $path => $positions) {
            $value = $nodeRead->string(self::nodeAt($tree, $path), 'value');
            if (!is_string($value)) {
                return false;
            }
            foreach ($positions as $at => $_) {
                if (!str_contains($characters, $value[$at] ?? '')) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * `TreeEquality::fingerprint()` of a read-back, with the fingerprint of each block in it by path, so the trials of
     * a round compare their leaves without hashing the read-back again.
     *
     * @param \MarkupCarve\Carve\Ast\Node $read
     *
     * @return array{string, array<string, string>}
     */
    public static function readPrints(Node $read): array
    {
        if ($read instanceof Document) {
            return (new CompareSession(new TextWriteContext()))->parts($read);
        }

        $array = (new ReadonlyInput(kinds: true, positions: false, nodeIds: false))->subtree($read);

        return TreeEquality::fingerprintParts($array, array_fill_keys(self::INLINE_CONTAINERS, true));
    }

    /**
     * The escapes `repair()` wrote its result with, null where it returned none.
     *
     * @return array<string, array<int, true>>|null
     */
    public function resultEscapes(): ?array
    {
        return $this->settledEscapes;
    }

    /**
     * The escapes of the last round `repair()` wrote, also where it returned none.
     *
     * @return array<string, array<int, true>>
     */
    public function lastEscapes(): array
    {
        return $this->escapes;
    }

    /**
     * C2-W-133: null means the repair could not settle inside the existing character budget.
     */
    public function repair(): ?string
    {
        $seen = [];
        $settled = null;
        $this->settledEscapes = null;
        $pairRounds = 0;
        $run = null;
        $logged = $this->escapes;
        for ($round = 0; $round < 8192; $round++) {
            $this->logTrials($logged);
            $logged = $this->escapes;
            $escapes = $this->escapes;
            $first = $this->first;
            $this->first = null;
            $source = $first === null
                ? $this->writer->bareSource($this->tree, $this->layout, $this->options, $escapes)
                : $first[0]['source'];
            if (!$this->charge($source)) {
                return $settled;
            }
            $key = hash('xxh3', $source . "\0" . serialize($this->attempts));
            if (isset($seen[$key])) {
                $this->keepStop([$seen, $settled, $pairRounds, $run, $logged, $round], false);

                return $settled;
            }
            $seen[$key] = true;
            // A pass that takes over its twin's stop does not need the comparison of its first round.
            if ($round === 0) {
                $resumed = $this->resumeRound($round, $source, $first, $escapes, $seen, $settled, $pairRounds, $run, $logged);
                if ($resumed !== null) {
                    unset($first);
                    if ($resumed) {
                        continue;
                    }

                    return $settled;
                }
            }
            $compared = $first ?? $this->compared($source, $escapes, $this->layout);
            unset($first);
            if ($round === 0 && $compared !== null && !$compared[1]['equal'] && $this->probed === null) {
                $fallback = $this->firstLinkFallback($source, $escapes, $compared, $seen);
                if ($fallback === 1) {
                    continue;
                }
                if ($fallback === -1) {
                    return $settled;
                }
            }
            if ($compared === null || $compared[1]['equal']) {
                if ($this->settlePairRound($source, $escapes, $pairRounds, $settled)) {
                    return $source;
                }

                continue;
            }
            [$candidate, $comparison] = $compared;
            unset($compared);
            if (!$this->finishComparedRound($escapes, $candidate, $comparison, $seen, $settled, $pairRounds, $run, $logged, $round)) {
                return $settled;
            }
            // The next round's write and parse do not need this round's candidate and read-back.
            unset($candidate, $comparison);
        }

        return $settled;
    }

    /**
     * @param int $round
     * @param string $source
     * @param array<mixed>|null $first
     * @param array<string, array<int, true>> $escapes
     * @param array<string, true> $seen
     * @param int $pairRounds
     * @param string|null $settled
     * @param array{string, int, int}|null $run
     * @param array<string, array<int, true>> $logged
     */
    private function resumeRound(
        int &$round,
        string $source,
        ?array $first,
        array $escapes,
        array &$seen,
        ?string &$settled,
        int &$pairRounds,
        ?array &$run,
        array &$logged,
    ): ?bool {
        $resumed = $this->resumedStop($source, $first === null ? $escapes : $this->firstEscapes);
        if ($resumed === null) {
            return null;
        }
        [$seen, $settled, $pairRounds, $run, $logged, $round] = $resumed;

        return $this->retestsAtStop($logged);
    }

    /**
     * Apply the round and keep its stop state.
     *
     * @param-out array{source: string, text: array<int, int>, paths: array<int, string>,
     *     nodes: array<int, array{string, string, int, int}>} $candidate
     * @param-out array{equal: bool, openers: array<string, array<int, true>>,
     *     moved: array<int, array{string, string, int, int, int}>} $comparison
     *
     * @param array<string, array<int, true>> $escapes
     * @param array{source: string, text: array<int, int>, paths: array<int, string>,
     *     nodes: array<int, array{string, string, int, int}>, ranges: array<string, array{int, int}>} $candidate
     * @param array{equal: bool, openers: array<string, array<int, true>>,
     *     moved: array<int, array{string, string, int, int, int}>, read: \MarkupCarve\Carve\Ast\Node\Document} $comparison
     * @param array<string, true> $seen
     * @param int $pairRounds
     * @param string|null $settled
     * @param array{string, int, int}|null $run
     * @param array<string, array<int, true>> $logged
     * @param int $round
     */
    private function finishComparedRound(
        array $escapes,
        array &$candidate,
        array &$comparison,
        array $seen,
        ?string $settled,
        int $pairRounds,
        ?array &$run,
        array $logged,
        int $round,
    ): bool {
        if (!$this->appliedRound($escapes, $candidate, $comparison)) {
            $this->keepStop([$seen, $settled, $pairRounds, $run, $logged, $round], true);
            $this->logTrials($logged);

            return $this->retestedTrials();
        }
        $run = $this->followedRun($escapes, $run);

        return true;
    }

    /**
     * @param-out array{
     *     array{source: string, text: array<int, int>, paths: array<int, string>,
     *         nodes: array<int, array{string, string, int, int}>, ranges: array<string, array{int, int}>},
     *     array{equal: bool, openers: array<string, array<int, true>>,
     *         moved: array<int, array{string, string, int, int, int}>, read: \MarkupCarve\Carve\Ast\Node\Document}
     * }|null $compared
     *
     * @param string $source
     * @param array<string, array<int, true>> $escapes
     * @param array{
     *     array{source: string, text: array<int, int>, paths: array<int, string>,
     *         nodes: array<int, array{string, string, int, int}>, ranges: array<string, array{int, int}>},
     *     array{equal: bool, openers: array<string, array<int, true>>,
     *         moved: array<int, array{string, string, int, int, int}>, read: \MarkupCarve\Carve\Ast\Node\Document}
     * } $compared
     * @param array<string, true> $seen
     */
    private function firstLinkFallback(string &$source, array &$escapes, ?array &$compared, array &$seen): int
    {
        if ($compared === null) {
            return 0;
        }
        $fallback = $this->linkFallback($escapes, $compared);
        if ($fallback === true) {
            return 1;
        }
        if ($fallback === null) {
            return 0;
        }
        [$source, $escapes] = $fallback;
        if (!$this->charge($source)) {
            return -1;
        }
        $compared = $this->compared($source, $escapes, $this->layout);
        $seen[hash('xxh3', $source . "\0" . serialize($this->attempts))] = true;

        return 2;
    }

    /**
     * @param string $source
     * @param array<string, array<int, true>> $escapes
     * @param string|null $settled
     * @param int $pairRounds
     */
    private function settlePairRound(string $source, array $escapes, int &$pairRounds, ?string &$settled): bool
    {
        // C2-W-146: the settled spelling is tested with the pair rules too, and their escapes go through the
        // rounds again; where those do not settle, the spelling before them stands.
        $asked = $pairRounds < 64 ? Text::treePairOpeners($this->tree, $this->escapes) : [];
        if (!$this->addAsked($asked)) {
            $this->settledEscapes = $escapes;

            return true;
        }
        $settled = $source;
        $this->settledEscapes = $escapes;
        $pairRounds++;

        return false;
    }
}
