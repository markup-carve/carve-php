<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Generated\WriterInline as Atom;
use MarkupCarve\Carve\Generated\WriterPositions as Position;

/**
 * C2-W-088 Stage B: the losses of a group no candidate repairs and the C2-W-146 lint escapes of a settled candidate, a
 * port of carve-js write-repair-stageb.ts `reportStageBLosses` and `finishStageBLint`.
 *
 * @internal
 */
trait PassesStageBLosses
{
    /**
     * @var int
     */
    private const MAX_LAZY_TRIALS = 8;

    /**
     * Emit borrowed inlines through their original hosts, including table alignment and sibling lint rounds.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param bool $first
     * @param \MarkupCarve\Carve\Writer\Check\AuthoredSlots $slots
     *
     * @return list<string>|null
     */
    public function recoveredLines(array $group, bool $first, AuthoredSlots $slots): ?array
    {
        $saved = $this->save();
        $this->w->authoredSlots = $slots;
        try {
            $this->rewrite($group);
            if (!$this->recoveredReadsBack($group, $first, $slots) || $this->w->exhausted()) {
                return null;
            }
            $this->finishStageBLint($group, $first);

            return $this->w->exhausted() ? null : $this->w->lines;
        } finally {
            $this->w->authoredSlots = null;
            $this->restore($saved);
        }
    }

    /**
     * C2-W-088: whether the group reads back with its restored slots, or with the authored prefixes of the lazy lines of
     * one more paragraph at a time.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param bool $first
     * @param \MarkupCarve\Carve\Writer\Check\AuthoredSlots $slots
     */
    private function recoveredReadsBack(array $group, bool $first, AuthoredSlots $slots): bool
    {
        if ($this->stageBReadsBack($group, $first)) {
            return true;
        }
        if ($slots->takeAffected()) {
            $this->rewrite($group);
            if ($this->w->exhausted()) {
                return false;
            }
            if ($this->stageBReadsBack($group, $first)) {
                return true;
            }
        }
        $paths = $slots->lazyPaths();
        $changed = false;
        $trials = 0;
        foreach ($paths as $index => $path) {
            $changed = $slots->keepLazyLines($path, $this->w->lines) || $changed;
            // C2-W-133: the last trial takes all remaining paragraphs.
            if (!$changed || ($index + 1 < count($paths) && $trials + 1 >= self::MAX_LAZY_TRIALS)) {
                continue;
            }
            $changed = false;
            $trials++;
            if ($this->stageBReadsBack($group, $first)) {
                return true;
            }
            if ($this->w->exhausted()) {
                return false;
            }
        }

        return false;
    }

    /**
     * Uses the final parse to report every inline sibling that collapsed into text.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param list<array{\MarkupCarve\Carve\Writer\Check\Node, string|null}> $bareLosses
     * @param \MarkupCarve\Carve\Writer\Check\Check $verified
     * @param int $lossStart
     */
    private function reportStageBLosses(array $group, array $bareLosses, Check $verified, int $lossStart): void
    {
        foreach ($group as $node) {
            $this->w->roundState()->refuseLeafLines($node, 0);
        }
        $surviving = $this->firstOfRepeatedBreaks($group);
        $parsed = $this->w->parsed?->children() ?? [];
        $this->reportCollapsedInlines($group, $parsed, $surviving);
        $losses = [];
        foreach ($verified->losses !== [] ? $verified->losses : $bareLosses as $loss) {
            if (!isset($surviving[spl_object_id($loss[0])])) {
                $losses[] = $loss;
            }
        }
        $losses = $this->narrowStageBLosses($group, $losses);
        foreach ($losses as [$node, $field]) {
            $this->w->lose($node, $field);
        }
        $this->reportBacktickLosses($group, $parsed);
        if ($losses === [] && count($this->w->lossLog) === $lossStart) {
            $this->reportUnread($group);
        }
    }

    /**
     * The pairs of a tree slot and the parsed slot at the same path, below `expected` and `actual` of the same type.
     *
     * @param \MarkupCarve\Carve\Writer\Check\Node $tree
     * @param \MarkupCarve\Carve\Writer\Check\Node $read
     *
     * @return list<array{list<\MarkupCarve\Carve\Writer\Check\Node>, list<\MarkupCarve\Carve\Writer\Check\Node>}>
     */
    private function slotPairs(Node $tree, Node $read): array
    {
        $readSlots = $read->slotLists();
        $pairs = [];
        foreach ($tree->slotLists() as $name => $children) {
            $pairs[] = [$children, $readSlots[$name] ?? []];
        }

        return $pairs;
    }

    /**
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $expected
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $actual
     *
     * @return list<array{\MarkupCarve\Carve\Writer\Check\Node, \MarkupCarve\Carve\Writer\Check\Node}>
     */
    private function zipNodes(array $expected, array $actual): array
    {
        $pairs = [];
        for ($at = 0, $n = min(count($expected), count($actual)); $at < $n; $at++) {
            $pairs[] = [$expected[$at], $actual[$at]];
        }

        return $pairs;
    }

    /**
     * A joined backtick run can absorb several code, math and raw siblings in one parse.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $expected
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $actual
     */
    private function reportBacktickLosses(array $expected, array $actual): void
    {
        $pending = $this->zipNodes($expected, $actual);
        while (($pair = array_pop($pending)) !== null) {
            [$tree, $read] = $pair;
            if ($tree->type !== $read->type) {
                continue;
            }
            foreach ($this->slotPairs($tree, $read) as [$children, $readChildren]) {
                $this->reportBacktickSlot($children, $readChildren);
                array_push($pending, ...$this->zipNodes($children, $readChildren));
            }
        }
    }

    /**
     * A joined run may skip spans before a later span of the same kind survives.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $expected
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $actual
     */
    private function reportBacktickSlot(array $expected, array $actual): void
    {
        $spans = array_values(array_filter($expected, $this->isBacktickSpan(...)));
        if (count($spans) < 2) {
            return;
        }
        $at = 0;
        foreach (array_filter($actual, $this->isBacktickSpan(...)) as $read) {
            $match = $at;
            while (isset($spans[$match]) && $spans[$match]->type !== $read->type) {
                $match++;
            }
            if ($match === count($spans)) {
                continue;
            }
            for (; $at < $match; $at++) {
                if (!$this->w->isLost($spans[$at])) {
                    $this->w->lose($spans[$at], null);
                }
            }
            $at++;
        }
    }

    private function isBacktickSpan(Node $node): bool
    {
        return in_array($node->kind, [NodeType::Code, NodeType::Math, NodeType::RawInline, NodeType::LiteralInline], true)
            && $node->value !== null;
    }

    /**
     * A child loss is reported at that child rather than at its wrapper.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param list<array{\MarkupCarve\Carve\Writer\Check\Node, string|null}> $losses
     *
     * @return list<array{\MarkupCarve\Carve\Writer\Check\Node, string|null}>
     */
    private function narrowStageBLosses(array $group, array $losses): array
    {
        $parents = [];
        $pending = $group;
        while (($node = array_pop($pending)) !== null) {
            foreach ($node->children() as $child) {
                $parents[spl_object_id($child)] = $node;
                $pending[] = $child;
            }
        }
        $wrappers = [];
        $lostNodes = array_column($losses, 0);
        foreach ($this->w->lossLog as [$lost]) {
            $lostNodes[] = $lost;
        }
        foreach ($lostNodes as $node) {
            for ($parent = $parents[spl_object_id($node)] ?? null; $parent !== null; $parent = $parents[spl_object_id($parent)] ?? null) {
                $wrappers[spl_object_id($parent)] = true;
            }
        }

        $kept = [];
        foreach ($losses as $loss) {
            if ($loss[1] !== null || !isset($wrappers[spl_object_id($loss[0])])) {
                $kept[] = $loss;
            }
        }

        return $kept;
    }

    /**
     * An earlier break of a consecutive run keeps its line; only the later breaks vanish on readback.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     *
     * @return array<int, true>
     */
    private function firstOfRepeatedBreaks(array $group): array
    {
        $found = [];
        $pending = $group;
        while (($node = array_pop($pending)) !== null) {
            foreach ($node->slotLists() as $children) {
                for ($at = 0, $n = count($children); $at + 1 < $n; $at++) {
                    if ($children[$at]->isBreak() && $children[$at + 1]->isBreak() && ($at === 0 || !$children[$at - 1]->isBreak())) {
                        $found[spl_object_id($children[$at])] = true;
                    }
                }
                array_push($pending, ...$children);
            }
        }

        return $found;
    }

    /**
     * A final parse that turns several inline siblings into one text node loses each structured sibling.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $expected
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $actual
     * @param array<int, true> $surviving
     */
    private function reportCollapsedInlines(array $expected, array $actual, array $surviving): void
    {
        $pending = $this->zipNodes($expected, $actual);
        while (($pair = array_pop($pending)) !== null) {
            [$tree, $read] = $pair;
            if ($tree->type !== $read->type) {
                continue;
            }
            foreach ($this->slotPairs($tree, $read) as [$children, $readChildren]) {
                if (count($children) > 1 && count($readChildren) === 1 && $readChildren[0]->kind === NodeType::Text) {
                    $this->reportCollapsedSlot($tree, $children, $surviving);

                    continue;
                }
                array_push($pending, ...$this->zipNodes($children, $readChildren));
            }
        }
    }

    /**
     * A single parsed text can hide nodes or incompatible fields of adjacent text.
     *
     * @param \MarkupCarve\Carve\Writer\Check\Node $owner
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $children
     * @param array<int, true> $surviving
     */
    private function reportCollapsedSlot(Node $owner, array $children, array $surviving): void
    {
        $allText = true;
        $fields = false;
        foreach ($children as $child) {
            $allText = $allText && $child->kind === NodeType::Text;
            $fields = $fields || $this->hasTextFields($child);
        }
        if ($allText && $fields) {
            $this->loseCollapsedTexts($owner, $children);

            return;
        }
        $collapsed = array_values(array_filter(
            $children,
            static fn (Node $child): bool => $child->kind !== NodeType::Text && !isset($surviving[spl_object_id($child)]),
        ));
        if (count($collapsed) <= 1 && ($collapsed[0]->kind ?? null) !== NodeType::Comment) {
            return;
        }
        foreach ($collapsed as $child) {
            $this->w->lose($child, null);
        }
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Check\Node $owner
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $children
     */
    private function loseCollapsedTexts(Node $owner, array $children): void
    {
        $leading = $children[0];
        $rest = array_slice($children, 1);
        $restFields = array_filter($rest, $this->hasTextFields(...));
        if (($leading->value ?? '') !== '' && trim($leading->value ?? '') === '' && $restFields !== []) {
            $this->w->lose($leading, 'value');
            foreach ($restFields as $child) {
                $this->w->lose($child, '');
            }

            return;
        }
        $this->w->lose($owner, null);
    }

    /**
     * Adjacent text with incompatible fields coalesces to one node on readback.
     */
    private function hasTextFields(Node $node): bool
    {
        if ($node->kind !== NodeType::Text) {
            return false;
        }
        foreach (array_keys($node->fieldMap()) as $key) {
            if (!in_array($key, ['type', 'value', 'pos', 'segments'], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * C2-W-146 runs after the escape candidate and keeps a lint escape only when the tree still reads back.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param bool $first
     */
    private function finishStageBLint(array $group, bool $first): void
    {
        $this->w->lintChecked = true;
        $marks = implode("\n", $this->w->lines);
        $table = count($group) === 1 && $group[0]->kind === NodeType::Table;
        $pairMark = preg_match($table ? Position::TABLE_PAIR_PATTERN : Position::PAIR_PATTERN, $marks) === 1;
        $hasCaret = str_contains($marks, Atom::CARET);
        $textLint = new TextLintEscapes();
        $checkText = $textLint->possible($marks);
        if (!$pairMark && !$hasCaret && !$checkText) {
            return;
        }
        $caret = $hasCaret ? $this->missingCaretEscapes($group) : [];
        if (!$checkText && $caret !== [] && (!$pairMark || $this->w->pairEscapes($group) === [])) {
            $lines = $this->batchCaretLines($caret);
            if ($lines !== null) {
                $original = $this->w->lines;
                $this->w->lines = $lines;
                $readsBack = $this->stageBReadsBack($group, $first);
                if (!$this->withinBudget($group)) {
                    return;
                }
                if ($readsBack) {
                    $this->w->roundState()->addEscapes($caret);

                    return;
                }
                $this->w->lines = $original;
            }
        }
        $this->lintRounds($group, $first, $pairMark, $caret, $checkText ? $textLint : null);
    }

    /**
     * Pair requests retain their pair-round cap. New text positions consume the document repair budget,
     * including retries of a rejected batch, and must advance the spelling on every successful write.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param bool $first
     * @param bool $pairMark
     * @param list<\MarkupCarve\Carve\Writer\Check\Escape> $caret
     * @param \MarkupCarve\Carve\Writer\Check\TextLintEscapes|null $text
     */
    private function lintRounds(array $group, bool $first, bool $pairMark, array $caret, ?TextLintEscapes $text): void
    {
        $saved = $text === null ? null : $this->save();
        if ($this->applyLintRounds($group, $first, $pairMark, $caret, $text, true) || $saved === null || $this->w->exhausted()) {
            return;
        }
        if (!$text->batched) {
            return;
        }
        // A later failure can invalidate an earlier batch. Replay the original request order up to that failure.
        $this->restore($saved);
        $this->applyLintRounds($group, $first, $pairMark, $caret, $text, false);
    }

    /**
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param bool $first
     * @param bool $pairMark
     * @param list<\MarkupCarve\Carve\Writer\Check\Escape> $caret
     * @param \MarkupCarve\Carve\Writer\Check\TextLintEscapes|null $text
     * @param bool $batch
     */
    private function applyLintRounds(
        array $group,
        bool $first,
        bool $pairMark,
        array $caret,
        ?TextLintEscapes $text,
        bool $batch,
    ): bool {
        $pairs = 0;
        while ($this->withinBudget($group)) {
            $initial = $pairMark && $pairs < self::MAX_PAIR_ROUNDS ? $this->w->pairEscapes($group) : [];
            if ($initial !== []) {
                $pairs++;
                // The enclosing write may still settle pairs on the coalesced readback.
                if ($pairs === self::MAX_PAIR_ROUNDS) {
                    $this->w->lintChecked = false;
                }
            }
            array_push($initial, ...$caret);
            $caret = [];
            $asked = $text?->together($this->w, $first, $group, $initial, $batch) ?? $initial;
            if ($asked === []) {
                return true;
            }
            if (!$this->tryLintEscapes($group, $first, $asked, $text?->direct)) {
                return false;
            }
        }

        return false;
    }

    /**
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param bool $first
     * @param list<\MarkupCarve\Carve\Writer\Check\Escape> $asked
     * @param \MarkupCarve\Carve\Writer\Check\LintTextRanges|null $direct
     */
    private function tryLintEscapes(array $group, bool $first, array $asked, ?LintTextRanges $direct): bool
    {
        $saved = $this->save();
        $this->w->roundState()->addEscapes($asked);
        $lines = $direct?->insert(implode("\n", $saved->lines), $asked);
        if ($lines === null) {
            $this->rewrite($group);
        } else {
            $this->w->lines = $lines;
            $this->w->shared->rewritten += strlen(implode("\n", $lines)) + 1;
        }
        if (!$this->withinBudget($group)) {
            return false;
        }
        if ($this->w->lines !== $saved->lines && $this->lintedReadsBack($group, $first, $direct)) {
            return true;
        }
        $this->restore($saved);
        $this->withinBudget($group);

        return false;
    }

    /**
     * C2-A-175: whether the group reads back, a lost ruby or small caps in it as its content.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param bool $first
     * @param \MarkupCarve\Carve\Writer\Check\LintTextRanges|null $direct
     */
    private function lintedReadsBack(array $group, bool $first, ?LintTextRanges $direct): bool
    {
        if ($this->stageBReadsBack($group, $first, $direct)) {
            return true;
        }
        $parsed = $this->w->parsed;

        return $parsed !== null && $this->w->shared->lostContent !== [] && !$direct?->changedStructure($parsed)
            && $this->onlyUnspelledLost($group, $first, count($this->w->lossLog), $parsed);
    }

    /**
     * C2-W-146 caret escapes only add backslashes before the text at their recorded starts. Make one candidate from
     * those positions instead of writing the group once per repair. A missing or changed range uses the usual write.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Escape> $caret
     *
     * @return list<string>|null
     */
    private function batchCaretLines(array $caret): ?array
    {
        $candidate = $this->w->groupCandidate;
        if ($candidate === null) {
            return null;
        }
        $source = implode("\n", $this->w->lines);
        $recorded = $candidate['source'];
        if ($recorded !== $source && $recorded !== $source . "\n") {
            return null;
        }
        $places = [];
        foreach ($caret as $escape) {
            if ($escape->at !== 0 || preg_match('~^/children/(\d+)(.*)$~', $escape->node->path, $match) !== 1) {
                return null;
            }
            $index = (int)$match[1] - $this->w->groupFirst;
            $path = '/children/' . $index . $match[2];
            $range = $candidate['ranges'][$path] ?? null;
            if ($index < 0 || $range === null) {
                return null;
            }
            $at = $range[0];
            if (($source[$at] ?? null) !== Atom::CARET || ($at > 0 && $source[$at - 1] === Atom::ESCAPE)) {
                return null;
            }
            $places[$at] = true;
        }
        ksort($places, SORT_NUMERIC);
        $repaired = '';
        $from = 0;
        foreach ($places as $at => $_) {
            $repaired .= substr($source, $from, $at - $from) . '\\';
            $from = $at;
        }

        return explode("\n", $repaired . substr($source, $from));
    }

    /**
     * The caret line escapes the candidate has not already placed.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     *
     * @return list<\MarkupCarve\Carve\Writer\Check\Escape>
     */
    private function missingCaretEscapes(array $group): array
    {
        $missing = [];
        foreach (self::caretLineEscapes($group) as $text) {
            if (!in_array(0, $this->w->escapesOf($text), true)) {
                $missing[] = new Escape($text, 0);
            }
        }

        return $missing;
    }
}
