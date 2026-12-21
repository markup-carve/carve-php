<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Generated\WriterInline as Atom;
use MarkupCarve\Carve\Json\TreeEquality;
use MarkupCarve\Carve\Layout\Layout;
use MarkupCarve\Carve\Node as TreeNode;

/**
 * @phpstan-import-type GroupRange from \MarkupCarve\Carve\Writer\WriteSession
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 * @phpstan-import-type BareRead from \MarkupCarve\Carve\Writer\WriteSession
 * @phpstan-import-type MarkedCandidate from \MarkupCarve\Carve\Writer\WriteSession
 * @phpstan-import-type MarkedBare from \MarkupCarve\Carve\Writer\WriteSession
 * @internal
 */
trait WriteBareEscapeChecks
{
    /**
     * The first Stage B candidate with doubled literal backslashes removed, once readback verifies the tree.
     *
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, DecodedValue> $options
     * @param \MarkupCarve\Carve\Writer\WriteResult $result
     */
    private function verifiedUnneededEscapes(
        Node $tree,
        ?Layout $layout,
        array $options,
        WriteResult $result,
    ): ?WriteResult {
        if ($result->diagnostics !== [] || !str_contains($result->source, '\\\\')) {
            return null;
        }
        $blocks = $this->nodeRead->childList($tree);
        if (count($blocks) !== 1 || !$this->nodeRead->is($blocks[0], NodeType::Paragraph)) {
            return null;
        }
        $bare = $this->bareSource($tree, $layout, $options, []);
        if (preg_match('/^\\{(?:[#.]|[A-Za-z_][A-Za-z0-9_-]*\\s*=)/', $bare) !== 1) {
            return null;
        }
        $candidate = str_replace('\\\\', '\\', $bare);
        if ($candidate === $bare) {
            return null;
        }

        return $this->readsBack($candidate, $this->trimmedPrint($tree, $layout, $options), $options)
            ? new WriteResult($candidate, []) : null;
    }

    /**
     * Whether the local write differs from the parsed source only by added
     * backslashes before the given punctuation.
     */
    private function onlyAddedEscapes(string $source, string $written, string $characters): bool
    {
        if (!str_ends_with($source, "\n")) {
            $source .= "\n";
        }
        $i = 0;
        $j = 0;
        $added = false;
        $sourceLength = strlen($source);
        $writtenLength = strlen($written);
        while ($i < $sourceLength && $j < $writtenLength) {
            if ($source[$i] === $written[$j]) {
                $i++;
                $j++;

                continue;
            }
            if ($written[$j] !== Atom::ESCAPE || !str_contains($characters, $source[$i])) {
                return false;
            }
            $added = true;
            $j++;
        }

        return $added && $i === $sourceLength && $j === $writtenLength;
    }

    /**
     * The conservative form the rounds could not improve on, else the report of `unrepaired()`.
     *
     * @param \MarkupCarve\Carve\Writer\WriteResult|null $fallback
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param \MarkupCarve\Carve\Writer\WriteResult $result
     * @param array<string, mixed> $options
     */
    private function unrepairedOr(?WriteResult $fallback, Node $tree, WriteResult $result, array $options): WriteResult
    {
        return $fallback ?? $this->unrepaired($tree, $result, $options);
    }

    /**
     * C2-W-091: the conservative form kept where the rounds find none, null where it reports a loss, the tree carries
     * round risk, or it reads as another tree.
     *
     * @param \MarkupCarve\Carve\Writer\WriteResult $result
     * @param bool $risk
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param string $treePrint
     * @param array<string, mixed> $options
     */
    private function conservativeFallback(
        WriteResult $result,
        bool $risk,
        Node $tree,
        string $treePrint,
        array $options,
    ): ?WriteResult {
        if ($risk || $result->diagnostics !== []) {
            return null;
        }

        return !$this->comparable($tree) || $this->readsBack($result->source, $treePrint, $options)
            || !$this->readerAccepts($tree, $options)
            ? $result
            : null;
    }

    /**
     * Whether the local write is taken where it reads back, without the rounds: the heuristics call it safe, or it
     * decided all its brackets and its only escapes are the glued braces of C2-W-125 case one, which give no kind
     * (C2-W-010, C2-W-088; carve-js `leavesKind`).
     *
     * @param bool $unchecked
     * @param bool $undecided
     * @param array<string, array<int, true>> $decided The other escapes of the local write, by text path.
     */
    private function takesLocalForm(bool $unchecked, bool $undecided, array $decided): bool
    {
        return $unchecked || (!$undecided && $decided === []);
    }

    /**
     * The local write with every undecided bracket escaped: the brackets alone first, since a sigil glued to a node
     * mostly forms nothing with it, and every opener where that does not read back.
     *
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, mixed> $options
     * @param string $treePrint
     *
     * @return array{
     *     \MarkupCarve\Carve\Writer\WriteResult,
     *     array<string, array<int, true>>,
     *     bool,
     *     array<string, array<int, true>>
     * }
     */
    private function conservativeWrite(Node $tree, ?Layout $layout, array $options, string $treePrint): array
    {
        $local = $this->localWrite($tree, $layout, $options, true, true);
        if ($local[0]->diagnostics !== [] || !$this->readsBack($local[0]->source, $treePrint, $options)) {
            $local = $this->localWrite($tree, $layout, $options, true);
        }

        return $local;
    }

    /**
     * `withPrunedNoteCarets()` on a local write the heuristics call safe, read back only where it holds a caret pair.
     *
     * @param \MarkupCarve\Carve\Writer\WriteResult $result
     * @param string|null $parsed
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, mixed> $options
     */
    private function uncheckedPruned(
        WriteResult $result,
        ?string $parsed,
        Node $tree,
        ?Layout $layout,
        array $options,
    ): WriteResult {
        if ($parsed === $result->source || !$this->notePrunable($result->source)) {
            return $result;
        }

        return $this->withPrunedNoteCarets($result, $this->trimmedPrint($tree, $layout, $options), $options, $parsed);
    }

    /**
     * `prunedNoteCarets()` on a local write that reads back: its case-five escapes do not see the text `^[` before.
     *
     * @param \MarkupCarve\Carve\Writer\WriteResult $result
     * @param string $treePrint
     * @param array<string, mixed> $options
     * @param string|null $parsed The source the tree was parsed from.
     */
    private function withPrunedNoteCarets(WriteResult $result, string $treePrint, array $options, ?string $parsed): WriteResult
    {
        $pruned = $this->prunedEmptyLabelBrackets(
            $this->prunedNoteCarets($result->source, $treePrint, $options, $parsed),
            $treePrint,
            $options,
        );

        return $pruned === $result->source ? $result : new WriteResult($pruned, $result->diagnostics);
    }

    /**
     * C2-I-089, C2-W-125 case five: behind a text `^[` of the line that is still open, and inside an inline footnote,
     * the `[^` and `^[` of link or span text are ordinary brackets, so the backslash the rounds wrote before the caret,
     * and those of the brackets of that text, are taken out where the form still reads back (carve-js
     * `prunableOpener`). In the span a backslash before the `[` of `^[` still counts it, and an escaped `]` closes
     * nothing (carve-js `noteSpans`).
     *
     * @param string $source
     * @param string $treePrint
     * @param array<string, mixed> $options
     * @param string|null $parsed The source the tree was parsed from.
     */
    private function prunedNoteCarets(string $source, string $treePrint, array $options, ?string $parsed = null): string
    {
        // A form equal to the source the tree was parsed from, up to its final line feed, reads back as that tree.
        $readsBack = fn (string $form): bool => $form === $parsed || $form === $parsed . "\n"
            || $this->readsBack($form, $treePrint, $options);
        if (!$this->notePrunable($source)) {
            return $source;
        }
        [$pruned, $starts] = $this->noteCaretStarts($source);
        if ($starts === []) {
            return $source;
        }
        // C2-W-088: the brackets of that text took their backslashes only as the partners of the caret pair.
        $bare = $this->bareNoteBrackets($source, $starts, ['[', ']', '^']);
        if ($bare !== $pruned && $readsBack($bare)) {
            return $bare;
        }
        if ($pruned !== $source && $readsBack($pruned)) {
            return $pruned;
        }
        // C2-W-125 case five keeps the caret's backslash where the link would not form without it.
        $brackets = $this->bareNoteBrackets($source, $starts, ['[', ']']);

        return $brackets !== $source && $brackets !== $bare && $readsBack($brackets) ? $brackets : $source;
    }

    /**
     * C2-W-125: a backslash the rounds left before the `[` of a text `[^]` is taken out where the form still reads back
     * and the bare parse reports no `[` kind in its leaf block (carve-js `prunableBracket`, `reportsBracketKind`).
     *
     * @param string $source
     * @param string $treePrint
     * @param array<string, mixed> $options
     * @param array<int, array{int, int, string, string, string}>|null $spans The groups `scopedRepair()` repaired alone
     *   in `$source`: a trial that drops bytes only there is read group by group, as those groups were.
     */
    private function prunedEmptyLabelBrackets(string $source, string $treePrint, array $options, ?array $spans = null): string
    {
        $at = strpos($source, '\\[^]');
        if ($at === false) {
            return $source;
        }
        [$leaves, $prints, $protected] = $this->bracketKindLeaves($source, $options);
        $sorted = $this->sortedLeaves($leaves);
        $positions = $this->prunableBrackets($source, $at, $leaves, $sorted);
        $pending = array_values(array_filter($positions, fn (int $offset): bool => !isset($protected[$offset])));
        // C2-W-010: the candidates are taken out together, so one parse decides many (carve-js `pruneInRounds`). A
        // candidate alone in a leaf that then differs keeps its backslash; of several there, the first is tried next.
        $removed = [];
        $waiting = [];
        $alone = [];
        for ($round = 0; $pending !== []; $round++) {
            if ($round === 16) {
                return $source;
            }
            $drop = [...$removed, ...$pending];
            sort($drop);
            $grouped = $spans !== null && $this->spansReadBack($source, $drop, $spans, $options, $alone);
            $read = $grouped ? null : $this->compare->read($this->withoutBytes($source, $drop), $options);
            if ($read === null || $this->compare->print($read) === $treePrint) {
                array_push($removed, ...$pending);
                $pending = $waiting;
                $waiting = [];

                continue;
            }
            $read = $this->leafBlocks($this->compare->withForms($read));
            if (count($read) !== count($prints)) {
                return $source;
            }
            $decided = [];
            $byLeaf = $this->pendingByLeaf($leaves, $sorted, $pending);
            foreach ($read as $index => $leaf) {
                if (TreeEquality::fingerprint($this->compare->form($leaf)) === $prints[$index]) {
                    continue;
                }
                $inside = $byLeaf[$index] ?? [];
                if ($inside === []) {
                    return $source;
                }
                foreach (count($inside) === 1 ? $inside : array_slice($inside, 1) as $at) {
                    $decided[$at] = true;
                }
                array_push($waiting, ...array_slice($inside, 1));
            }
            $pending = array_values(array_filter($pending, fn (int $at): bool => !isset($decided[$at])));
            if ($pending === []) {
                sort($waiting);
                $pending = $waiting;
                $waiting = [];
            }
        }
        sort($removed);

        return $this->withoutBytes($source, $removed);
    }

    /**
     * The offsets of the unescaped backslashes before a text `[^]`, from `$at` on, whose leaf reports no `[` kind.
     *
     * @param string $source
     * @param int $at
     * @param array<array{int, int, bool}> $leaves
     * @param array<int>|null $sorted
     *
     * @return array<int>
     */
    private function prunableBrackets(string $source, int $at, array $leaves, ?array $sorted): array
    {
        $pending = [];
        for (; $at !== false; $at = strpos($source, '\\[^]', $at + 1)) {
            $run = 0;
            while ($at - $run > 0 && $source[$at - $run - 1] === Atom::ESCAPE) {
                $run++;
            }
            if ($run % 2 === 0 && !$this->reportsBracketKind($leaves, $sorted, $at)) {
                $pending[] = $at;
            }
        }

        return $pending;
    }

    /**
     * `$source` without the bytes at the ascending offsets `$drop`.
     *
     * @param string $source
     * @param array<int> $drop
     */
    private function withoutBytes(string $source, array $drop): string
    {
        $out = '';
        $from = 0;
        foreach ($drop as $at) {
            $out .= substr($source, $from, $at - $from);
            $from = $at + 1;
        }

        return $out . substr($source, $from);
    }

    /**
     * Whether every byte of `$drop` lies in a group of `$spans`, and each such group without them reads back alone.
     *
     * @param string $source
     * @param array<int> $drop Sorted offsets.
     * @param array<int, array{int, int, string, string, string}> $spans
     * @param array<string, mixed> $options
     * @param array<string, bool> $alone The groups read so far, by source.
     */
    private function spansReadBack(string $source, array $drop, array $spans, array $options, array &$alone): bool
    {
        $s = 0;
        $count = count($spans);
        $inside = [];
        foreach ($drop as $at) {
            while ($s < $count && $spans[$s][1] <= $at) {
                $s++;
            }
            if ($s === $count || $at < $spans[$s][0]) {
                return false;
            }
            $inside[$s][] = $at - $spans[$s][0];
        }
        foreach ($inside as $s => $offsets) {
            [$start, $end, $before, $after, $print] = $spans[$s];
            $text = $before . $this->withoutBytes(substr($source, $start, $end - $start), $offsets) . $after;
            $alone[$text] ??= $this->readsBack($text, $print, $options);
            if (!$alone[$text]) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<array{int, int, bool}> $leaves
     * @param array<int>|null $sorted
     * @param int $at
     */
    private function reportsBracketKind(array $leaves, ?array $sorted, int $at): bool
    {
        $index = $this->leafAt($leaves, $sorted, $at);

        return $index !== null && $leaves[$index][2];
    }

    /**
     * The indexes of the leaves with a range, by start, where those ranges do not overlap; null where they do.
     *
     * @param array<array{int, int, bool}> $leaves
     *
     * @return array<int>|null
     */
    private function sortedLeaves(array $leaves): ?array
    {
        $sorted = [];
        $last = -1;
        foreach ($leaves as $index => [$start, $end]) {
            if ($start < 0 || $end <= $start) {
                continue;
            }
            if ($start < $last) {
                return null;
            }
            $sorted[] = $index;
            $last = $end;
        }

        return $sorted;
    }

    /**
     * The first leaf whose range holds `$at`: a binary search over `sortedLeaves()`, a scan where that is null.
     *
     * @param array<array{int, int, bool}> $leaves
     * @param array<int>|null $sorted
     * @param int $at
     */
    private function leafAt(array $leaves, ?array $sorted, int $at): ?int
    {
        if ($sorted === null) {
            foreach ($leaves as $index => [$start, $end]) {
                if ($start <= $at && $at < $end) {
                    return $index;
                }
            }

            return null;
        }
        $low = 0;
        $high = count($sorted) - 1;
        while ($low <= $high) {
            $middle = ($low + $high) >> 1;
            [$start, $end] = $leaves[$sorted[$middle]];
            if ($at < $start) {
                $high = $middle - 1;
            } elseif ($at >= $end) {
                $low = $middle + 1;
            } else {
                return $sorted[$middle];
            }
        }

        return null;
    }

    /**
     * The pending offsets inside each leaf, in their pending order.
     *
     * @param array<array{int, int, bool}> $leaves
     * @param array<int>|null $sorted
     * @param array<int> $pending
     *
     * @return array<int, list<int>>
     */
    private function pendingByLeaf(array $leaves, ?array $sorted, array $pending): array
    {
        $byLeaf = [];
        if ($sorted === null) {
            foreach ($leaves as $index => [$start, $end]) {
                if (!is_int($index)) {
                    continue;
                }
                $inside = array_values(array_filter($pending, fn (int $at): bool => $start <= $at && $at < $end));
                if ($inside !== []) {
                    $byLeaf[$index] = $inside;
                }
            }

            return $byLeaf;
        }
        foreach ($pending as $at) {
            $index = $this->leafAt($leaves, $sorted, $at);
            if ($index !== null) {
                $byLeaf[$index][] = $at;
            }
        }

        return $byLeaf;
    }

    /**
     * The leaf blocks of the parse of `$source` by their range, each with whether the parse of its bare text, every
     * backslash before ASCII punctuation taken out, holds more nodes that open on a bracket (C2-W-088).
     *
     * @param string $source
     * @param array<string, mixed> $options
     *
     * @return array{array<array{int, int, bool}>, array<string>, array<int, true>} Leaf ranges, fingerprints and image escapes.
     */
    private function bracketKindLeaves(string $source, array $options): array
    {
        $bare = (string)preg_replace_callback(
            '/\\\\(.)/s',
            fn (array $m): string => Text::isPunct($m[1]) ? $m[1] : $m[0],
            $source,
        );
        $bareLeaves = $this->leafBlocks($this->compare->read($bare, $options));
        $leaves = $this->leafBlocks($this->compare->withForms($this->compare->read($source, $options)));
        $found = [];
        $prints = [];
        $protected = [];
        foreach ($leaves as $index => $leaf) {
            $protected += $this->imageEscapes($leaf, $source);
            $range = $this->nodeRead->offsets($leaf) ?? [-1, -1];
            $other = $bareLeaves[$index] ?? null;
            $reported = count($bareLeaves) !== count($leaves) || $other === null || $this->moreBracketNodes($other, $leaf, $bare);
            $found[] = [$range[0], $range[1], $reported];
            $prints[] = TreeEquality::fingerprint($this->compare->form($leaf));
        }

        return [$found, $prints, $protected];
    }

    /**
     * Alt text has its own bracket spelling. Only ordinary inline text participates in note pruning.
     *
     * @param \MarkupCarve\Carve\Ast\Node $leaf
     * @param string $source
     *
     * @return array<int, true>
     */
    private function imageEscapes(Node $leaf, string $source): array
    {
        $protected = [];
        foreach ($this->descendants($leaf) as $node) {
            if (!$this->nodeRead->is($node, NodeType::Image)) {
                continue;
            }
            [$start, $end] = $this->nodeRead->offsets($node) ?? [0, 0];
            $image = substr($source, $start, $end - $start);
            for ($at = strpos($image, '\\[^]'); $at !== false; $at = strpos($image, '\\[^]', $at + 1)) {
                $protected[$start + $at] = true;
            }
        }

        return $protected;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node A read-back or one of its nodes.
     *
     * @return array<\MarkupCarve\Carve\Ast\Node>
     */
    private function leafBlocks(Node $node): array
    {
        $leaves = [];
        foreach ($this->nodeRead->childList($node) as $child) {
            if (isset(TreeNode::INLINE_PARENTS[$this->nodeRead->kind($child)->value ?? ''])) {
                $leaves[] = $child;
            } else {
                array_push($leaves, ...$this->leafBlocks($child));
            }
        }

        return $leaves;
    }

    /**
     * Whether `$bare` holds more nodes of a type that opens on a bracket of `$text` (`[`, `^[`, `![`) than `$tree`.
     *
     * @param \MarkupCarve\Carve\Ast\Node $bare
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param string $text
     */
    private function moreBracketNodes(Node $bare, Node $tree, string $text): bool
    {
        $counts = [];
        foreach ($this->descendants($bare) as $node) {
            $start = $this->nodeRead->offsets($node)[0] ?? -1;
            $opens = $start >= 0 && (($text[$start] ?? '') === Atom::OPEN
                || (($text[$start + 1] ?? '') === Atom::OPEN && in_array($text[$start] ?? '', ['!', Atom::CARET], true)));
            if ($opens) {
                $type = Kinds::name($node);
                $counts[$type] = ($counts[$type] ?? 0) + 1;
            }
        }
        foreach ($this->descendants($tree) as $node) {
            $type = Kinds::name($node);
            if (isset($counts[$type])) {
                $counts[$type]--;
            }
        }

        return array_filter($counts, fn (int $count): bool => $count > 0) !== [];
    }

    /**
     * The nodes below `$root` that are not text.
     *
     * @param \MarkupCarve\Carve\Ast\Node $root
     *
     * @return array<\MarkupCarve\Carve\Ast\Node>
     */
    private function descendants(Node $root): array
    {
        $found = [];
        $pending = $this->nodeRead->childList($root);
        while ($pending !== []) {
            $node = array_pop($pending);
            if (!$this->nodeRead->is($node, NodeType::Text)) {
                $found[] = $node;
            }
            foreach ($this->nodeRead->childList($node) as $child) {
                $pending[] = $child;
            }
        }

        return $found;
    }

    /**
     * The source without the backslash before the caret of each `[\\^` inside a note, and the offsets of the brackets
     * whose text `bareNoteBrackets()` may write bare.
     *
     * @param string $source
     *
     * @return array{string, array<int>}
     */
    private function noteCaretStarts(string $source): array
    {
        $pruned = '';
        $from = 0;
        $open = [];
        $notes = 0;
        $crossedLine = false;
        $starts = [];
        $n = strlen($source);
        // The next caret pair with an escaped bracket and the next line end, found once per position so the scan stays
        // linear.
        $noteCaret = -1;
        $refCaret = -1;
        $lineEnd = -1;
        for ($at = strcspn($source, "[]\n"); $at < $n; $at += 1 + strcspn($source, "[]\n", $at + 1)) {
            $noteCaret = $this->nextCaretPosition($source, '^\\[', $noteCaret, $at);
            $refCaret = $this->nextCaretPosition($source, '\\[^', $refCaret, $at);
            $caret = $noteCaret === false ? $refCaret : ($refCaret === false ? $noteCaret : min($noteCaret, $refCaret));
            $lineEnd = $this->nextCaretPosition($source, "\n", $lineEnd, $at);
            $ch = $source[$at];
            $before = $at > 0 ? $source[$at - 1] : '';
            if ($ch === "\n") {
                // An escaped note closer can leave the would-be note open across a soft break.
                $crossedLine = true;
            } elseif ($ch === Atom::OPEN) {
                $note = $before === Atom::CARET || ($before === Atom::ESCAPE && $at > 1 && $source[$at - 2] === Atom::CARET);
                $pruneAcrossLine = !$crossedLine || substr($source, $at + 3, 2) === Atom::CLOSE . Atom::TAIL;
                // C2-W-125 case eight across a line is decided on the tree (`Inline::markCaseEightLinks()`), and a
                // reference written as authored keeps its spelling (C2-W-075).
                if (
                    !$note && $notes > 0 && !$crossedLine && substr($source, $at + 1, 2) === '\\^'
                    && substr($source, $at + 3, 2) !== Atom::CLOSE . Atom::OPEN
                ) {
                    $pruned .= substr($source, $from, $at + 1 - $from);
                    $from = $at + 2;
                    $starts[] = $at;
                } elseif (
                    !$note && $before !== Atom::ESCAPE && $notes > 0 && $pruneAcrossLine && $caret !== false
                    && ($lineEnd === false || $caret < $lineEnd)
                ) {
                    // An escaped bracket opens no text, so nothing up to the line end is its content.
                    $starts[] = $at;
                }
                $open[] = $note;
                $notes += $note ? 1 : 0;
                if ($note) {
                    $crossedLine = false;
                }
            } elseif ($before !== Atom::ESCAPE && array_pop($open) === true) {
                $notes--;
            }
        }
        if ($starts === []) {
            return [$source, []];
        }

        return [$pruned . substr($source, $from), $starts];
    }

    private function nextCaretPosition(string $source, string $needle, int|false $last, int $at): int|false
    {
        return $last !== false && $last < $at ? strpos($source, $needle, $at) : $last;
    }

    /**
     * Whether the source holds a caret pair with an escape that `prunedNoteCarets()` may take out.
     */
    private function notePrunable(string $source): bool
    {
        return str_contains($source, '[\\^') || str_contains($source, '^\\[') || str_contains($source, '\\[^');
    }

    /**
     * The source with the backslash taken out before each of `$chars` in the text that starts at each offset of
     * `$starts`, up to the bare `]` that closes it.
     *
     * @param string $source
     * @param array<int> $starts The offsets of the `[` before an escaped caret.
     * @param array<string> $chars The escaped characters whose backslash is taken out.
     */
    private function bareNoteBrackets(string $source, array $starts, array $chars): string
    {
        $bare = '';
        $from = 0;
        $n = strlen($source);
        $done = 0;
        foreach ($starts as $start) {
            if ($start < $done) {
                continue;
            }
            $depth = 0;
            for ($at = $start; $at < $n && $source[$at] !== "\n"; $at++) {
                $ch = $source[$at];
                if ($ch === Atom::ESCAPE && in_array($source[$at + 1] ?? '', $chars, true)) {
                    $bare .= substr($source, $from, $at - $from);
                    $from = $at + 1;
                    $at++;
                } elseif ($ch === Atom::ESCAPE) {
                    $at++;
                } elseif ($ch === Atom::OPEN) {
                    $depth++;
                } elseif ($ch === Atom::CLOSE && --$depth === 0) {
                    break;
                }
            }
            $done = $at;
        }

        return $bare . substr($source, $from);
    }
}
