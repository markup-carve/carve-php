<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Json\DeepJson;
use MarkupCarve\Carve\Json\TreeEquality;
use MarkupCarve\Carve\Writer\RoundTrace;

/**
 * The writer state's side of a round of the escaping test (C2-W-088): placing and removing escapes, saving and
 * restoring the written lines, and reading the group back.
 *
 * @phpstan-import-type Saved from \MarkupCarve\Carve\Writer\Check\Round
 * @phpstan-import-type Starts from \MarkupCarve\Carve\Writer\Check\Round
 * @phpstan-import-type Texts from \MarkupCarve\Carve\Writer\Check\Round
 *
 * @internal
 */
final class RoundState
{
    public function __construct(private readonly WriterState $w)
    {
    }

    /**
     * One round of the test of C2-W-089 on `group`, which stands in `w->lines`. False where the group reads back as its
     * blocks. C2-W-088 places all escapes reported by the same read-back parse.
     *
     * @param \MarkupCarve\Carve\Writer\Check\Node $document
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param bool $initial
     * @param \MarkupCarve\Carve\Writer\Check\ChainStep|null $step
     * @param bool $first
     */
    public function settle(Node $document, array $group, bool $first, bool $initial, ?ChainStep $step = null): bool
    {
        $check = $this->compareWithLinkFallback($document, $group, $first, $initial);
        // The link fallback can rewrite the group during comparison. Trace the candidate `settle` actually decides.
        $traceSource = RoundTrace::$hook === null ? null : $this->source($first);
        $beforeEscapes = $traceSource === null ? [] : $this->w->escapes;
        // C2-W-125 tries to form a missing node separately from the constructs C2-W-088 found in the read-back parse.
        $check->round()->dropEarlyTrials();
        $this->w->passMemoState()->logTrials($check->trials);
        $dropped = $check->round()->dropIdleTrial($this->w, $group, $first);
        $dropped = $check->round()->dropIdleLeads($this->w, $group, $first) || $dropped;
        $check->round()->deferRepairs();
        $dropped = $check->round()->dropIdleTrials($this->w, $group, $first) || $dropped;
        if ($dropped && $check->changes() === 0) {
            $check->round()->trace($this->w, $document, $traceSource, $beforeEscapes);

            return true;
        }
        $check->round()->keepCodeTrial();
        $check->round()->dropLineDuplicates();
        if ($this->w->kindRounds) {
            $beforeKinds = $check->escapes;
            $check->round()->escapeReportedKinds($this->w, $group);
            $added = array_slice($check->escapes, count($beforeKinds));
            // C2-W-088 (carve-js#6360): a bulk backtick candidate keeps what the round asked for before the kinds; the
            // closing run of a code span the parse holds is no reported opener.
            $check->beforeKinds = $check->allTicks($added)
                ? array_values(array_filter($beforeKinds, static fn (Escape $escape): bool => !Check::has($check->codeClosers, $escape)))
                : null;
        }
        $check->compare()->extendChains();
        $check->round()->extendForms($this->w, $group);
        $check->round()->extendClosers($this->w, $group);
        $check->compare()->escapeCappedRun();
        $check->closerBatch()->extend();
        $check->round()->dropEscapesAfterConstruct($this->w, $group, $first);
        $check->round()->retestTrials($this->w, $group, $first);
        $this->w->passMemoState()->logTrials($check->escapes);
        if ($check->changes() === 0 && $check->losses !== [] && $first && !$this->w->blankFirst) {
            // C2-W-005: what only line 1 reads differently is written below one blank line, and the rounds go on there.
            $this->w->blankFirst = Compare::compareGroup($this->w, $document, $group, $this->source(false), false)->losses === [];
            if ($this->w->blankFirst) {
                $check->round()->trace($this->w, $document, $traceSource, $beforeEscapes);

                return true;
            }
        }
        $this->w->lastCheck = $check;

        if ($step !== null) {
            $step->escape = $check->closerBatch()->openerOnly();
        }
        $changed = $check->round()->applyChanges($this->w);
        $check->round()->trace($this->w, $document, $traceSource, $beforeEscapes);

        return $changed;
    }

    /**
     * The written group as the parse reads it: behind a blank line where it is not the first group.
     */
    public function source(bool $first): string
    {
        return ($first ? '' : "\n") . implode("\n", $this->w->lines) . "\n";
    }

    /**
     * C2-W-088, C2-W-125 case five: the first round writes the brackets of link text bare. Where the round asks
     * nothing and the bare text reads back, or reports a construct without asking for repair inside a link, the
     * brackets stay bare. Otherwise the lone brackets in link text take their backslash (`linkFallback`) and the
     * group is compared again.
     *
     * @param \MarkupCarve\Carve\Writer\Check\Node $document
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param bool $initial
     * @param bool $first
     */
    private function compareWithLinkFallback(Node $document, array $group, bool $first, bool $initial): Check
    {
        $attempts = $initial && $this->w->sawLink && !$this->w->linkFallback ? Round::copyAttempts($this->w->attempts) : null;
        $check = Compare::compareGroup($this->w, $document, $group, $this->source($first), $first);
        if ($attempts === null) {
            return $check;
        }
        if ($check->round()->asksNothing() && $this->readsBack($group, $first)) {
            return $check;
        }
        if ($check->round()->reportsConstruct($group) && !$check->round()->linkRepairRequested($group)) {
            // C2-W-125: the case backslash is placed in this round, beside the kind escapes (carve#6656, carve#6681).
            $this->w->linkFallback = true;

            return $check;
        }
        $this->w->attempts = $attempts;
        $this->w->linkFallback = true;
        $this->resetLines();
        $this->w->writeGroup($group);

        return Compare::compareGroup($this->w, $document, $group, $this->source($first), $first);
    }

    public function writtenBraced(Node $node): bool
    {
        return ($node->kind === NodeType::Emphasis || $node->kind === NodeType::Strong)
            && ($this->w->isBracedAnyway($node) || ($this->w->forms[spl_object_id($node)] ?? 0) > 0);
    }

    /**
     * The type and fields of `node` and of everything below it, without positions.
     */
    public function contentKey(Node $node): string
    {
        $w = $this->w;
        $id = spl_object_id($node);
        $known = $w->shared->contentKeys[$id] ?? null;
        if ($known !== null) {
            return $known;
        }
        $fields = $node->fieldMap();
        unset($fields['pos'], $fields['children']);
        $children = implode(',', array_map(static fn (Node $child): string => $w->roundState()->contentKey($child), $node->children()));
        $key = json_encode($fields, JSON_PARTIAL_OUTPUT_ON_ERROR, DeepJson::DEPTH) . "[{$children}]";
        $w->shared->held[] = $node;
        $w->shared->contentKeys[$id] = $key;

        return $key;
    }

    /**
     * C2-W-125: once every other form lost a node, a trial that gives the tree with every placed escape is taken.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param bool $first
     * @param array<int, list<int>> $placed
     * @param int $at
     * @param \MarkupCarve\Carve\Writer\Check\Node $node
     */
    private function givesTree(array $group, bool $first, array $placed, Node $node, int $at): bool
    {
        $all = $placed;
        Round::insert($all, new Escape($node, $at));
        $parsed = $this->w->groupTree($group, $first, $all)->children();
        if (count($parsed) !== count($group)) {
            return false;
        }
        foreach ($parsed as $index => $block) {
            if (Compare::writerEqual($this->w, $group[$index], $block)) {
                continue;
            }
            $read = Compare::withLostContentRead($this->w, $group[$index]);
            if ($read === null || TreeEquality::fingerprint($read) !== $block->print()) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether a trial escape changes the tree with earlier escapes in place, or gives it in a form of `wholeTrials`.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param int $at
     * @param \MarkupCarve\Carve\Writer\Check\Node $node
     * @param bool $first
     */
    public function isAsked(array $group, bool $first, Node $node, int $at): bool
    {
        $w = $this->w;
        $saved = $this->save();
        $order = [];
        Round::textOrder($group, $order);
        $rank = $order[spl_object_id($node)] ?? -1;
        $left = [];
        foreach ($w->escapes as $id => $offsets) {
            $own = $order[$id] ?? -1;
            if ($own < $rank) {
                $left[$id] = $offsets;
            } elseif ($id === spl_object_id($node)) {
                $left[$id] = array_values(array_filter($offsets, static fn (int $offset): bool => $offset < $at));
            }
        }
        $escaped = $left;
        $escaped[spl_object_id($node)] = [...($left[spl_object_id($node)] ?? []), $at];
        $w->escaped[spl_object_id($node)] = $node;
        $without = $this->w->groupTree($group, $first, $left);
        $asked = !Compare::treesEqual($this->w->groupTree($group, $first, $escaped), $without);
        if (!$asked) {
            $w->passMemoState()->noteRead(PassMemo::READ_WHOLE_TRIALS);
            $asked = $w->wholeTrials && $this->givesTree($group, $first, $saved['escapes'], $node, $at);
            if (!$w->wholeTrials) {
                $kept = $saved['escapes'];
                $w->passMemoState()->noteWholeTest(static fn (): bool => $w->roundState()->givesTree($group, $first, $kept, $node, $at));
            }
        }
        $this->restore($saved);

        return $asked;
    }

    /**
     * @return list<int>
     */
    public function subsetOrder(int $length): array
    {
        if (!isset($this->w->subsetOrders[$length])) {
            $order = range(0, (1 << $length) - 1);
            usort($order, static fn (int $a, int $b): int => (Round::bitCount($a) <=> Round::bitCount($b)) ?: $a <=> $b);
            $this->w->subsetOrders[$length] = $order;
        }

        return $this->w->subsetOrders[$length];
    }

    /**
     * @param list<\MarkupCarve\Carve\Writer\Check\Escape> $added
     */
    public function addEscapes(array $added): void
    {
        $touched = [];
        foreach ($added as $escape) {
            $id = spl_object_id($escape->node);
            $this->w->escapes[$id][] = $escape->at;
            $this->w->escaped[$id] = $escape->node;
            $touched[$id] = true;
        }
        foreach (array_keys($touched) as $id) {
            sort($this->w->escapes[$id]);
        }
    }

    public function removeEscape(Escape $escape): void
    {
        $id = spl_object_id($escape->node);
        $place = array_search($escape->at, $this->w->escapes[$id] ?? [], true);
        if ($place !== false) {
            array_splice($this->w->escapes[$id], $place, 1);
        }
    }

    /**
     * A form a comparison asked for: the node keeps it whatever stands before it.
     */
    public function setForm(Node $node): void
    {
        $id = spl_object_id($node);
        unset($this->w->glued[$id]);
        $this->w->forms[$id] = ($this->w->forms[$id] ?? 0) + 1;
        $this->w->shared->held[] = $node;
    }

    /**
     * C2-W-016: a lost inline node holds a leaf whose later line would open a block; that leaf is refused.
     */
    public function refuseLeafLines(Node $node, int $depth): void
    {
        if ($depth > Round::MAX_LEAF_DEPTH || $node->kind === NodeType::Paragraph || $node->kind === NodeType::ListItem) {
            return;
        }
        if (in_array($node->type, Round::LINE_LEAVES, true)) {
            if (Round::hasOpenerLine($node->value ?? '')) {
                $this->w->lose($node, 'value');
            }

            return;
        }
        foreach ($node->children() as $child) {
            $this->refuseLeafLines($child, $depth + 1);
        }
    }

    /**
     * C2-W-002: whether the written group reads back as its blocks.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param bool $first
     */
    private function readsBack(array $group, bool $first): bool
    {
        return $this->groupEqual($group, Compare::parseChunk($this->w, $this->source($first))->children());
    }

    /**
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $parsed
     * @param bool|null $crEnds Whether a written line ends in a CR, where the caller knows.
     */
    public function groupEqual(array $group, array $parsed, ?bool $crEnds = null): bool
    {
        if (count($parsed) !== count($group)) {
            return false;
        }
        foreach ($parsed as $at => $node) {
            if (!Compare::writerEqual($this->w, $group[$at], $node, $crEnds)) {
                return false;
            }
        }

        return true;
    }

    private function resetLines(): void
    {
        foreach (array_keys($this->w->glued) as $id) {
            if (($this->w->forms[$id] ?? 0) === 1) {
                unset($this->w->forms[$id]);
            }
        }
        $this->w->glued = [];
        $this->w->lines = [];
        $this->w->starts = [];
    }

    /**
     * The state a trial test writes over, to restore after it.
     *
     * @phpstan-return Saved
     */
    public function save(): array
    {
        return ['escapes' => $this->w->escapes, 'escaped' => $this->w->escaped, 'lines' => $this->w->lines, 'starts' => $this->w->starts];
    }

    /**
     * @phpstan-param Saved $saved
     */
    public function restore(array $saved): void
    {
        $this->w->escapes = $saved['escapes'];
        $this->w->escaped = $saved['escaped'];
        $this->w->lines = $saved['lines'];
        $this->w->starts = $saved['starts'];
    }

    /**
     * @param array<int, list<int>> $escapes
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     */
    public function useEscapes(array $escapes, array $group): void
    {
        $this->w->escapes = $escapes;
        $missing = array_diff_key($escapes, $this->w->escaped);
        if ($missing === []) {
            return;
        }
        $pending = $group;
        while ($missing !== [] && ($node = array_pop($pending)) !== null) {
            $id = spl_object_id($node);
            if ($node->kind === NodeType::Text && isset($missing[$id])) {
                $this->w->escaped[$id] = $node;
                unset($missing[$id]);
            }
            foreach ($node->slotLists() as $children) {
                array_push($pending, ...$children);
            }
        }
    }
}
