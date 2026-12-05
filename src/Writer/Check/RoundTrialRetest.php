<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use MarkupCarve\Carve\Json\TreeEquality;

/**
 * Helpers moved from the owning parser or writer to keep that class focused.
 *
 * @internal
 */
trait RoundTrialRetest
{
    /**
     * C2-W-092, C2-W-152: a line whose opener this round escapes takes no second backslash on that opener.
     */
    private static function dropLineDuplicates(Check $check): void
    {
        if ($check->lineEscapes === []) {
            return;
        }
        $trials = [];
        foreach ($check->trials as $trial) {
            $trials[spl_object_id($trial)] = true;
        }
        for ($place = count($check->escapes) - 1; $place >= 0; $place--) {
            $escape = $check->escapes[$place];
            $line = $check->lineEscapes[spl_object_id($escape->node)] ?? null;
            $opener = $line !== null && in_array($escape->at, Compare::openerOffsets($escape->node->value ?? ''), true);
            if (!$opener || isset($line[$escape->at])) {
                continue;
            }
            if (isset($trials[spl_object_id($escape)]) || isset($check->ownEscapes[spl_object_id($escape->node)][$escape->at])) {
                array_splice($check->escapes, $place, 1);
            }
        }
    }

    /**
     * The group written with the escapes `escapes` and parsed (carve-js `groupTree`).
     *
     * @phpstan-impure
     *
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param bool $first
     * @param array<int, list<int>> $escapes
     */
    private static function groupTree(WriterState $w, array $group, bool $first, array $escapes): Node
    {
        self::useEscapes($w, $escapes, $group);
        $w->lines = [];
        $w->starts = [];
        $w->writeGroup($group);

        return Compare::parseChunk($w, self::source($w, $first));
    }

    /**
     * C2-W-125: once every other form lost a node, a trial that gives the tree with every placed escape is taken.
     *
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param bool $first
     * @param array<int, list<int>> $placed
     * @param int $at
     * @param \MarkupCarve\Carve\Writer\Check\Node $node
     */
    private static function givesTree(WriterState $w, array $group, bool $first, array $placed, Node $node, int $at): bool
    {
        $all = $placed;
        self::insert($all, new Escape($node, $at));
        $parsed = self::groupTree($w, $group, $first, $all)->children();
        if (count($parsed) !== count($group)) {
            return false;
        }
        foreach ($parsed as $index => $block) {
            if (Compare::writerEqual($w, $group[$index], $block)) {
                continue;
            }
            $read = Compare::withLostContentRead($w, $group[$index]);
            if ($read === null || !TreeEquality::same($read, $block->toArray())) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether a trial escape changes the tree with earlier escapes in place, or gives it in a form of `wholeTrials`.
     *
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param int $at
     * @param \MarkupCarve\Carve\Writer\Check\Node $node
     * @param bool $first
     */
    private static function isAsked(WriterState $w, array $group, bool $first, Node $node, int $at): bool
    {
        $saved = self::save($w);
        $order = [];
        self::textOrder($group, $order);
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
        $without = self::groupTree($w, $group, $first, $left);
        $asked = !Compare::treesEqual(self::groupTree($w, $group, $first, $escaped), $without);
        if (!$asked) {
            PassMemo::noteRead($w, PassMemo::READ_WHOLE_TRIALS);
            $asked = $w->wholeTrials && self::givesTree($w, $group, $first, $saved['escapes'], $node, $at);
            if (!$w->wholeTrials) {
                $kept = $saved['escapes'];
                PassMemo::noteWholeTest($w, static fn (): bool => self::givesTree($w, $group, $first, $kept, $node, $at));
            }
        }
        self::restore($w, $saved);

        return $asked;
    }

    /**
     * Text nodes in source order, so a trial sees the escapes already placed to its left.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $nodes
     * @param array<int, int> $order
     */
    private static function textOrder(array $nodes, array &$order): void
    {
        foreach ($nodes as $node) {
            if ($node->type === 'text') {
                $order[spl_object_id($node)] = count($order);
            }
            foreach ($node->slotLists() as $slot) {
                self::textOrder($slot, $order);
            }
        }
    }

    /**
     * The trial log a retest of the round reads, or null where the round asks for a change, loses nothing, or finds
     * the log empty or closed (none, retested or past its cap). The pass notes which of them it read (`PassMemo`).
     *
     * @return non-empty-list<\MarkupCarve\Carve\Writer\Check\Escape>|null
     */
    private static function retestLog(WriterState $w, Check $check): ?array
    {
        $log = $w->trialLog;
        if ($check->changes() > 0 || $check->losses === []) {
            return null;
        }
        if ($log === null || $w->trialsRetested || count($log) > self::MAX_RETESTED_TRIALS) {
            PassMemo::noteLogClosed($w);

            return null;
        }
        PassMemo::noteRead($w, PassMemo::READ_TRIAL_LOG);

        return $log === [] ? null : $log;
    }

    /**
     * C2-W-125: where the pass loses a node, the trials of its log are tested again together with the other escapes
     * the pass asked for, fewest first, and the first set that gives the tree is taken.
     *
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param \MarkupCarve\Carve\Writer\Check\Check $check
     * @param bool $first
     */
    private static function retestTrials(WriterState $w, array $group, bool $first, Check $check): void
    {
        $log = self::retestLog($w, $check);
        if ($log === null) {
            return;
        }
        $w->trialsRetested = true;
        $saved = self::save($w);
        $base = $w->escapes;
        $log = array_values(array_filter(
            $log,
            static fn (Escape $entry): bool => !in_array($entry->at, $base[spl_object_id($entry->node)] ?? [], true),
        ));
        if ($log === []) {
            return;
        }
        $found = -1;
        foreach (self::subsetOrder(count($log)) as $subset) {
            if ($w->shared->chars > $w->shared->limit || $w->shared->rewritten > $w->shared->limit) {
                break;
            }
            $escapes = $base;
            foreach ($log as $bit => $entry) {
                if (($subset & (1 << $bit)) !== 0) {
                    self::insert($escapes, $entry);
                }
            }
            $parsed = self::groupTree($w, $group, $first, $escapes);
            if ($w->shared->chars > $w->shared->limit || $w->shared->rewritten > $w->shared->limit) {
                break;
            }
            if (self::groupEqual($w, $group, $parsed->children())) {
                $found = $subset;

                break;
            }
        }
        self::restore($w, $saved);
        if ($found < 0) {
            return;
        }
        foreach ($log as $bit => $escape) {
            if (($found & (1 << $bit)) !== 0) {
                $check->escapes[] = $escape;
            }
        }
    }

    /**
     * @return list<int>
     */
    private static function subsetOrder(int $length): array
    {
        if (!isset(self::$subsetOrders[$length])) {
            $order = range(0, (1 << $length) - 1);
            usort($order, static fn (int $a, int $b): int => (self::bitCount($a) <=> self::bitCount($b)) ?: $a <=> $b);
            self::$subsetOrders[$length] = $order;
        }

        return self::$subsetOrders[$length];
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
     * C2-W-088: backtick trials that the test kept stopped a code span of the parse, which reports the backtick kind.
     */
    private static function keepCodeTrial(Check $check): void
    {
        if ($check->trials === []) {
            return;
        }
        foreach ($check->trials as $trial) {
            if (!Check::has($check->codeTrials, $trial) || !in_array($trial, $check->escapes, true)) {
                return;
            }
        }
        $check->trials = [];
    }
}
