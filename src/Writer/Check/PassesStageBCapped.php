<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Generated\WriterInline as Atom;

/**
 * C2-W-088: probe several depth-capped bracket kind rounds with one parse and keep only proven jumps.
 *
 * @internal
 */
trait PassesStageBCapped
{
    private int $cappedWait = 0;

    private int $cappedBackoff = 1;

    private function cappedRuns(Check $failed): ?CappedRuns
    {
        if ($failed->escapes === [] || $failed->forms !== [] || $failed->retracted !== []) {
            return null;
        }
        $runs = [];
        $longest = 0;
        foreach ($failed->escapes as $escape) {
            $recorded = null;
            foreach ($failed->capped as $cap) {
                if ($cap[0] === $escape->node && $cap[1] === $escape->at) {
                    $recorded = $cap;

                    break;
                }
            }
            if ($recorded === null) {
                return null;
            }
            $node = $escape->node;
            $stop = $recorded[2];
            foreach ($failed->escapes as $other) {
                if ($other->node === $node && $other->at > $escape->at) {
                    $stop = min($stop, $other->at);
                }
            }
            $held = array_fill_keys($this->w->escapesOf($node), true);
            $offsets = [$escape->at];
            $value = $node->value ?? '';
            for (
                $at = strpos($value, Atom::OPEN, $escape->at + 1);
                $at !== false
                && $at < $stop;
                $at = strpos($value, Atom::OPEN, $at + 1)
            ) {
                if (!isset($held[$at])) {
                    $offsets[] = $at;
                }
            }
            $longest = max($longest, count($offsets));
            $runs[] = [$node, $offsets];
        }

        return new CappedRuns($runs, $longest);
    }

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
        $runs = $this->cappedRuns($failed);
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
            if ($this->asksExactly($group, $runs->round($to), $trial)) {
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
     * Whether the failed parse asks for the escapes `wanted` and nothing else.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param list<\MarkupCarve\Carve\Writer\Check\Escape> $wanted
     * @param \MarkupCarve\Carve\Writer\Check\Check $failed
     */
    private function asksExactly(array $group, array $wanted, Check $failed): bool
    {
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
        $verified = $this->save();
        $low = $good + 1;
        $high = $to;
        $placed = $to;
        while ($low < $high) {
            $middle = $low + intdiv($high - $low, 2);
            $runs->place($this->w, $placed, $middle);
            $placed = $middle;
            $trial = $this->cappedTrial($document, $group, $lead);
            if ($trial === null) {
                $this->restore($verified);

                return 'kept';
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
            $this->restore($verified);

            return 'kept';
        }
        if ($exact === true) {
            return 'kept';
        }
        $runs->place($this->w, $low, $to);
        $all = $this->cappedTrial($document, $group, $lead);
        if ($all === null) {
            $this->restore($verified);

            return 'kept';
        }
        if ($all === true) {
            return 'kept';
        }
        $runs->place($this->w, $to, $good);

        return 'stayed';
    }
}
