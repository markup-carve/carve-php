<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Writer\RoundTrace;

/**
 * @phpstan-import-type Saved from \MarkupCarve\Carve\Writer\Check\Round
 * @phpstan-import-type Starts from \MarkupCarve\Carve\Writer\Check\Round
 * @phpstan-import-type Texts from \MarkupCarve\Carve\Writer\Check\Round
 * @internal
 */
trait RoundRules1
{
    /**
     * One round of the test of C2-W-089 on `group`, which stands in `w->lines`. False where the group reads back as its
     * blocks. C2-W-088 places all escapes reported by the same read-back parse.
     *
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param \MarkupCarve\Carve\Writer\Check\Node $document
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param bool $initial
     * @param \MarkupCarve\Carve\Writer\Check\ChainStep|null $step
     * @param bool $first
     */
    public static function settle(WriterState $w, Node $document, array $group, bool $first, bool $initial, ?ChainStep $step = null): bool
    {
        $check = self::compareWithLinkFallback($w, $document, $group, $first, $initial);
        // The link fallback can rewrite the group during comparison. Trace the candidate `settle` actually decides.
        $traceSource = RoundTrace::$hook === null ? null : self::source($w, $first);
        $beforeEscapes = $traceSource === null ? [] : $w->escapes;
        // C2-W-125 tries to form a missing node separately from the constructs C2-W-088 found in the read-back parse.
        self::dropEarlyTrials($check);
        PassMemo::logTrials($w, $check->trials);
        $dropped = self::dropIdleTrial($w, $check, $group, $first);
        $dropped = self::dropIdleLeads($w, $group, $first, $check) || $dropped;
        self::deferRepairs($check);
        $dropped = self::dropIdleTrials($w, $check, $group, $first) || $dropped;
        if ($dropped && $check->changes() === 0) {
            self::trace($w, $document, $check, $traceSource, $beforeEscapes);

            return true;
        }
        self::keepCodeTrial($check);
        self::dropLineDuplicates($check);
        if ($w->kindRounds) {
            $beforeKinds = $check->escapes;
            self::escapeReportedKinds($w, $check, $group);
            $added = array_slice($check->escapes, count($beforeKinds));
            // C2-W-088 (carve-js#6360): a bulk backtick candidate keeps what the round asked for before the kinds; the
            // closing run of a code span the parse holds is no reported opener.
            $check->beforeKinds = $check->allTicks($added)
                ? array_values(array_filter($beforeKinds, static fn (Escape $escape): bool => !Check::has($check->codeClosers, $escape)))
                : null;
        }
        Compare::extendChains($check);
        self::extendForms($w, $check, $group);
        self::extendClosers($w, $check, $group);
        Compare::escapeCappedRun($check);
        CloserBatch::extend($check);
        self::dropEscapesAfterConstruct($w, $group, $first, $check);
        self::retestTrials($w, $group, $first, $check);
        PassMemo::logTrials($w, $check->escapes);
        if ($check->changes() === 0 && $check->losses !== [] && $first && !$w->blankFirst) {
            // C2-W-005: what only line 1 reads differently is written below one blank line, and the rounds go on there.
            $w->blankFirst = Compare::compareGroup($w, $document, $group, self::source($w, false), false)->losses === [];
            if ($w->blankFirst) {
                self::trace($w, $document, $check, $traceSource, $beforeEscapes);

                return true;
            }
        }
        $w->lastCheck = $check;

        if ($step !== null) {
            $step->escape = CloserBatch::openerOnly($check);
        }
        $changed = self::applyChanges($w, $check);
        self::trace($w, $document, $check, $traceSource, $beforeEscapes);

        return $changed;
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param \MarkupCarve\Carve\Writer\Check\Node $document
     * @param \MarkupCarve\Carve\Writer\Check\Check $check
     * @param string|null $source
     * @param array<int, list<int>> $before
     */
    private static function trace(WriterState $w, Node $document, Check $check, ?string $source, array $before): void
    {
        $hook = RoundTrace::$hook;
        if ($hook === null || $source === null) {
            return;
        }
        $placed = [];
        foreach ($w->escapes as $id => $offsets) {
            $node = $w->escaped[$id] ?? null;
            if ($node === null) {
                continue;
            }
            foreach ($offsets as $at) {
                if (!in_array($at, $before[$id] ?? [], true)) {
                    $placed[$node->path][$at] = true;
                }
            }
        }
        $hook(
            $document->toArray(),
            md5($source),
            self::traceEscapes($check->constructs),
            self::traceEscapes($check->trials),
            $placed,
        );
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Writer\Check\Escape> $escapes
     *
     * @return array<string, array<int, true>>
     */
    private static function traceEscapes(array $escapes): array
    {
        $mapped = [];
        foreach ($escapes as $escape) {
            $mapped[$escape->node->path][$escape->at] = true;
        }

        return $mapped;
    }

    /**
     * The written group as the parse reads it: behind a blank line where it is not the first group.
     */
    public static function source(WriterState $w, bool $first): string
    {
        return ($first ? '' : "\n") . implode("\n", $w->lines) . "\n";
    }

    /**
     * The escape of a round that asks for nothing but the escape of one construct's opener (write-chain.ts).
     */
    public static function openerOnly(Check $check): ?Escape
    {
        if (
            count($check->escapes) !== 1 || count($check->forms) + count($check->retracted) + count($check->trials) > 0
            || $check->losses !== [] || $check->misaligned || count($check->constructs) !== 1
        ) {
            return null;
        }
        $escape = $check->escapes[0];

        return Check::has($check->constructs, $escape) ? $escape : null;
    }

    /**
     * C2-W-088, C2-W-125 case five: the first round writes the brackets of link text bare. Where the round asks
     * nothing and the bare text reads back, or reports a construct without asking for repair inside a link, the
     * brackets stay bare. Otherwise the lone brackets in link text take their backslash (`linkFallback`) and the
     * group is compared again.
     *
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param \MarkupCarve\Carve\Writer\Check\Node $document
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param bool $initial
     * @param bool $first
     */
    private static function compareWithLinkFallback(WriterState $w, Node $document, array $group, bool $first, bool $initial): Check
    {
        $attempts = $initial && $w->sawLink && !$w->linkFallback ? self::copyAttempts($w->attempts) : null;
        $check = Compare::compareGroup($w, $document, $group, self::source($w, $first), $first);
        if ($attempts === null) {
            return $check;
        }
        if (self::asksNothing($check) && self::readsBack($w, $group, $first)) {
            return $check;
        }
        if (self::reportsConstruct($check, $group) && !self::linkRepairRequested($group, $check)) {
            // C2-W-125: the case backslash is placed in this round, beside the kind escapes (carve#6656, carve#6681).
            $w->linkFallback = true;

            return $check;
        }
        $w->attempts = $attempts;
        $w->linkFallback = true;
        self::resetLines($w);
        $w->writeGroup($group);

        return Compare::compareGroup($w, $document, $group, self::source($w, $first), $first);
    }

    private static function asksNothing(Check $check): bool
    {
        return $check->constructs === [] && $check->escapes === [] && $check->forms === [] && $check->retracted === []
            && $check->losses === [] && !$check->misaligned;
    }

    /**
     * Whether the parse holds a construct the tree does not hold. In a group with a caret pair, case eight can keep a
     * text `^[` bare, so there only a construct on another text `[` counts.
     *
     * @param \MarkupCarve\Carve\Writer\Check\Check $check
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     */
    private static function reportsConstruct(Check $check, array $group): bool
    {
        if ($check->constructs === []) {
            return false;
        }
        $caretPair = false;
        foreach ($group as $node) {
            $caretPair = $caretPair || Compare::holdsCaretPair($node);
        }
        if (!$caretPair) {
            return true;
        }
        foreach ($check->constructs as $escape) {
            $value = $escape->node->value ?? '';
            if (($value[$escape->at] ?? '') === '[' && ($escape->at === 0 || $value[$escape->at - 1] !== '^')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the comparison asks for an escape, form or loss in a link or one of its descendants.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param \MarkupCarve\Carve\Writer\Check\Check $check
     */
    private static function linkRepairRequested(array $group, Check $check): bool
    {
        $asked = [];
        foreach ($check->escapes as $escape) {
            $asked[spl_object_id($escape->node)] = true;
        }
        foreach ($check->losses as [$node]) {
            $asked[spl_object_id($node)] = true;
        }
        foreach ($check->forms as $node) {
            $asked[spl_object_id($node)] = true;
        }
        if ($asked === []) {
            return false;
        }
        $pending = array_map(static fn (Node $node): array => [$node, false], $group);
        while (($item = array_pop($pending)) !== null) {
            [$node, $inside] = $item;
            $inside = $inside || $node->kind === NodeType::Link;
            if ($inside && isset($asked[spl_object_id($node)])) {
                return true;
            }
            foreach ($node->children() as $child) {
                $pending[] = [$child, $inside];
            }
        }

        return false;
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Writer\Check\Attempt> $attempts
     *
     * @return array<int, \MarkupCarve\Carve\Writer\Check\Attempt>
     */
    private static function copyAttempts(array $attempts): array
    {
        $copy = [];
        foreach ($attempts as $id => $attempt) {
            $copy[$id] = new Attempt($attempt->step, $attempt->escapes, $attempt->node);
        }

        return $copy;
    }

    /**
     * A reported construct's opener can settle the tree before repairs beside its marks are needed.
     *
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param \MarkupCarve\Carve\Writer\Check\Check $check
     * @param bool $first
     */
    private static function dropEscapesAfterConstruct(WriterState $w, array $group, bool $first, Check $check): void
    {
        if ($check->constructs === [] || count($check->escapes) <= count($check->constructs) || $check->forms !== []) {
            return;
        }
        foreach ($check->constructs as $escape) {
            $pair = substr($escape->node->value ?? '', $escape->at, 2);
            if ($pair !== '{-' && $pair !== '{+') {
                return;
            }
        }
        $kept = array_values(array_filter($check->escapes, static fn (Escape $escape): bool => Check::has($check->constructs, $escape)));
        if ($kept === []) {
            return;
        }
        $saved = self::save($w);
        $candidates = $w->escapes;
        foreach ($kept as $escape) {
            self::insert($candidates, $escape);
        }
        $parsed = self::groupTree($w, $group, $first, $candidates)->children();
        $equal = self::groupEqual($w, $group, $parsed);
        self::restore($w, $saved);
        if ($equal) {
            $check->escapes = $kept;
        }
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param \MarkupCarve\Carve\Writer\Check\Check $check
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param bool $first
     */
    private static function dropIdleTrial(WriterState $w, Check $check, array $group, bool $first): bool
    {
        $trial = count($check->trials) === 1 ? $check->trials[0] : null;
        if ($trial === null || self::isAsked($w, $group, $first, $trial->node, $trial->at)) {
            return false;
        }
        foreach ($check->escapes as $place => $escape) {
            if ($escape->node === $trial->node && $escape->at === $trial->at) {
                array_splice($check->escapes, $place, 1);

                break;
            }
        }
        unset($check->marks[spl_object_id($trial->node)][$trial->at]);

        return true;
    }

    /**
     * C2-W-088, C2-W-125: the escape of a closer that ended a node early, or that the content took from the text behind
     * it, or that lengthens a node, waits for the parse after the escape of the reported construct.
     */
    private static function deferRepairs(Check $check): void
    {
        if ($check->constructs === []) {
            return;
        }
        $kept = [];
        foreach ($check->escapes as $escape) {
            $deferred = !Check::has($check->constructs, $escape) && (Check::has($check->closers, $escape)
                || Check::has($check->behind, $escape)
                || (Check::has($check->lengthening, $escape) && !Check::has($check->pairedLengthening, $escape)));
            if ($deferred) {
                unset($check->marks[spl_object_id($escape->node)][$escape->at]);

                continue;
            }
            $kept[] = $escape;
        }
        $check->escapes = $kept;
        $check->earlyClosers = array_values(array_filter(
            $check->earlyClosers,
            static fn (array $closer): bool => in_array($closer[1], $check->escapes, true),
        ));
    }

    /**
     * C2-W-125, C2-W-088: a content-start trial among several is tested on its own in the group, like a lone one.
     *
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param \MarkupCarve\Carve\Writer\Check\Check $check
     * @param bool $first
     */
    private static function dropIdleLeads(WriterState $w, array $group, bool $first, Check $check): bool
    {
        $count = count($check->trials);
        if ($count < 2 || $count > 4 || $check->leadTrials === []) {
            return false;
        }
        $dropped = false;
        foreach ($check->trials as $trial) {
            if (!Check::has($check->leadTrials, $trial) || self::isAsked($w, $group, $first, $trial->node, $trial->at)) {
                continue;
            }
            $place = array_search($trial, $check->escapes, true);
            if ($place !== false) {
                array_splice($check->escapes, $place, 1);
            }
            unset($check->marks[spl_object_id($trial->node)][$trial->at]);
            $dropped = true;
        }
        if ($dropped) {
            $check->trials = array_values(array_filter(
                $check->trials,
                static fn (Escape $trial): bool => in_array($trial, $check->escapes, true),
            ));
        }

        return $dropped;
    }

    /**
     * C2-W-125: a trial that changes nothing beside the other escapes of the round is taken out, where the parse reads
     * no node the tree lacks (carve#6687).
     *
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param \MarkupCarve\Carve\Writer\Check\Check $check
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param bool $first
     */
    private static function dropIdleTrials(WriterState $w, Check $check, array $group, bool $first): bool
    {
        $count = count($check->trials);
        if ($count < 2 || $count > self::MAX_RETESTED_TRIALS || !self::readsNoOtherNode($check->w->parsed, $group)) {
            return false;
        }
        $saved = self::save($w);
        $base = [];
        foreach ($w->escapes as $id => $offsets) {
            $base[$id] = array_values(array_filter($offsets, static function (int $at) use ($check, $id): bool {
                foreach ($check->retracted as $escape) {
                    if (spl_object_id($escape->node) === $id && $escape->at === $at) {
                        return false;
                    }
                }

                return true;
            }));
        }
        $withEscapes = static function (array $escapes) use ($base): array {
            $all = $base;
            foreach ($escapes as $escape) {
                self::insert($all, $escape);
            }

            return $all;
        };
        $dropped = false;
        $all = self::groupTree($w, $group, $first, $withEscapes($check->escapes));
        // The later trial goes first, so the earlier one, which the rounds of C2-W-088 reach first, is kept.
        foreach (array_reverse($check->trials) as $trial) {
            $others = array_values(array_filter($check->escapes, static fn (Escape $escape): bool => $escape !== $trial));
            $without = self::groupTree($w, $group, $first, $withEscapes($others));
            if (!Compare::treesEqual($all, $without)) {
                continue;
            }
            $all = $without;
            $check->escapes = $others;
            unset($check->marks[spl_object_id($trial->node)][$trial->at]);
            $check->trials = array_values(array_filter($check->trials, static fn (Escape $other): bool => $other !== $trial));
            $dropped = true;
        }
        self::restore($w, $saved);

        return $dropped;
    }

    /**
     * Whether each leaf block of `parsed` holds, beside text and breaks, only inline nodes that equal nodes of the same
     * leaf of the tree, in their order.
     *
     * @param \MarkupCarve\Carve\Writer\Check\Node|null $parsed
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     */
    private static function readsNoOtherNode(?Node $parsed, array $group): bool
    {
        if ($parsed === null) {
            return false;
        }
        $read = self::leafBlocks($parsed->children());
        $tree = self::leafBlocks($group);
        if (count($read) !== count($tree)) {
            return false;
        }
        foreach ($read as $index => $leaf) {
            $held = $tree[$index]->children();
            $heldCount = count($held);
            $at = 0;
            foreach ($leaf->children() as $node) {
                if ($node->kind === NodeType::Text || $node->isBreak()) {
                    continue;
                }
                while ($at < $heldCount && !Compare::treesEqual($held[$at], $node)) {
                    $at++;
                }
                if ($at++ === $heldCount) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $nodes
     *
     * @return list<\MarkupCarve\Carve\Writer\Check\Node>
     */
    private static function leafBlocks(array $nodes): array
    {
        $leaves = [];
        $pending = array_reverse($nodes);
        while (($node = array_pop($pending)) !== null) {
            if (Compare::isInlineParent($node)) {
                $leaves[] = $node;
            } else {
                array_push($pending, ...array_reverse($node->children()));
            }
        }

        return $leaves;
    }

    /**
     * C2-W-125, case eight: the trials of a round that escaped an early note closer read the note it undoes.
     */
    private static function dropEarlyTrials(Check $check): void
    {
        if (!$check->earlyCloser) {
            return;
        }
        foreach ($check->trials as $trial) {
            $place = array_search($trial, $check->escapes, true);
            if ($place !== false) {
                array_splice($check->escapes, $place, 1);
            }
            unset($check->marks[spl_object_id($trial->node)][$trial->at]);
        }
        $check->trials = [];
    }

    /**
     * C2-W-075: a reference whose recorded text did not read back is written from the tree, and so is each reference of
     * the group recorded with the same text.
     *
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param \MarkupCarve\Carve\Writer\Check\Check $check
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     */
    private static function extendForms(WriterState $w, Check $check, array $group): void
    {
        $texts = [];
        foreach ($check->forms as $node) {
            $raw = $w->recordedRaw($node);
            if ($raw !== null) {
                $texts[$raw] = true;
            }
        }
        if ($texts === []) {
            return;
        }
        $asked = [];
        foreach ($check->forms as $node) {
            $asked[spl_object_id($node)] = true;
        }
        $pending = $group;
        while (($node = array_pop($pending)) !== null) {
            $raw = isset($asked[spl_object_id($node)]) || ($w->forms[spl_object_id($node)] ?? 0) > 0 ? null : $w->recordedRaw($node);
            if ($raw !== null && isset($texts[$raw])) {
                $check->forms[] = $node;
                $asked[spl_object_id($node)] = true;
            }
            foreach ($node->slotLists() as $children) {
                array_push($pending, ...$children);
            }
        }
    }
}
