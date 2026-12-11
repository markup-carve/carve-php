<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use MarkupCarve\Carve\Ast\NodeType;

/**
 * C2-W-088: probe several depth-capped bracket kind rounds with one parse and keep only proven jumps.
 *
 * @internal
 */
trait PassesStageBCapped
{
    private int $cappedWait = 0;

    private int $cappedBackoff = 1;

    /**
     * @param \MarkupCarve\Carve\Writer\Check\Node $document
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param \MarkupCarve\Carve\Writer\Check\Check $failed
     * @param bool $lead
     *
     * @return 'kept'|'moved'|'stayed'|'refused'
     */
    private function cappedAhead(Node $document, array $group, bool $lead, Check $failed): string
    {
        if ($this->cappedWait > 0) {
            $this->cappedWait--;

            return 'stayed';
        }
        $runs = CappedRuns::from($this->w, $failed);
        if ($runs === null || $runs->longest < 2) {
            return 'stayed';
        }
        $saved = $this->save();
        $good = 0;
        $step = 2;
        while ($good + 2 <= $runs->longest) {
            $to = min($good + $step, $runs->longest);
            if ($to < $good + 2) {
                break;
            }
            $runs->place($this->w, $good, $to);
            $trial = $this->cappedTrial($document, $group, $lead);
            if ($trial === null) {
                return 'refused';
            }
            if ($trial === true) {
                $result = $this->settleCapped($document, $group, $lead, $runs, $good, $to);
                if ($result !== 'stayed') {
                    return $result;
                }

                break;
            }
            if ($this->cappedAsksRound($group, $runs, $trial, $to)) {
                $good = $to;
                $step *= 2;

                continue;
            }
            $runs->place($this->w, $to, $good);
            $step = intdiv($to - $good, 2);
        }
        if ($good === 0) {
            $this->restore($saved);
            $this->cappedWait = $this->cappedBackoff;
            $this->cappedBackoff *= 2;

            return 'stayed';
        }
        $runs->place($this->w, $good, $good + 1);
        $this->cappedBackoff = 1;

        return 'moved';
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Check\Node $document
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param bool $lead
     *
     * @return \MarkupCarve\Carve\Writer\Check\Check|true|null True when the candidate reads back, null when the budget is spent.
     */
    private function cappedTrial(Node $document, array $group, bool $lead): Check|bool|null
    {
        $this->rewrite($group);
        if (!$this->withinBudget($group)) {
            return null;
        }
        if ($this->stageBReadsBack($group, $lead)) {
            return true;
        }

        return $this->stageBCompare($document, $group, $lead, $this->w->parsed, true);
    }

    /**
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param int $at
     * @param \MarkupCarve\Carve\Writer\Check\Check $failed
     * @param \MarkupCarve\Carve\Writer\Check\CappedRuns $runs
     */
    private function cappedAsksRound(array $group, CappedRuns $runs, Check $failed, int $at): bool
    {
        $wanted = $runs->round($at);
        if (
            $wanted === [] || count($failed->escapes) !== count($wanted)
            || $failed->forms !== [] || $failed->retracted !== []
        ) {
            return false;
        }
        foreach ($failed->escapes as $escape) {
            $matches = false;
            foreach ($wanted as $request) {
                if ($request->node === $escape->node && $request->at === $escape->at) {
                    $matches = true;

                    break;
                }
            }
            if (!$matches) {
                return false;
            }
        }
        $saved = $this->save();
        $before = $this->cappedEscapeCount($group);
        $this->addRequested($group, $failed);
        $exact = $this->cappedEscapeCount($group) === $before + count($wanted);
        $this->restore($saved);

        return $exact;
    }

    /**
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     */
    private function cappedEscapeCount(array $group): int
    {
        $count = 0;
        foreach (self::groupNodes($group) as $node) {
            if ($node->kind === NodeType::Text) {
                $count += count($this->w->escapesOf($node));
            }
        }

        return $count;
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Check\Node $document
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param int $to
     * @param int $good
     * @param \MarkupCarve\Carve\Writer\Check\CappedRuns $runs
     * @param bool $lead
     *
     * @return 'kept'|'stayed'|'refused'
     */
    private function settleCapped(Node $document, array $group, bool $lead, CappedRuns $runs, int $good, int $to): string
    {
        $low = $good + 1;
        $high = $to;
        $placed = $to;
        while ($low < $high) {
            $middle = $low + intdiv($high - $low, 2);
            $runs->place($this->w, $placed, $middle);
            $placed = $middle;
            $trial = $this->cappedTrial($document, $group, $lead);
            if ($trial === null) {
                return 'refused';
            }
            if ($trial === true) {
                $high = $middle;
            } else {
                $low = $middle + 1;
            }
        }
        $runs->place($this->w, $placed, $low);
        $exact = $this->cappedTrial($document, $group, $lead);
        if ($exact === null) {
            return 'refused';
        }
        if ($exact === true) {
            return 'kept';
        }
        $runs->place($this->w, $low, $to);
        $all = $this->cappedTrial($document, $group, $lead);
        if ($all === null) {
            return 'refused';
        }
        if ($all === true) {
            return 'kept';
        }
        $runs->place($this->w, $to, $good);

        return 'stayed';
    }
}
