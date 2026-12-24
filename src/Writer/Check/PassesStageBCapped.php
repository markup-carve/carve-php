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
    /**
     * @var int The fewest rounds a jump takes: two to place and the one its parse has to ask for.
     */
    private const LEAST_ROUNDS = 3;

    private int $cappedWait = 0;

    private int $cappedBackoff = 1;

    /**
     * Where the capped run of each reported opener ends in its text; null where the parse asks for anything else.
     *
     * @return list<int>|null
     */
    private function cappedEnds(Check $failed): ?array
    {
        if ($failed->escapes === [] || $failed->forms !== [] || $failed->retracted !== []) {
            return null;
        }
        $ends = [];
        foreach ($failed->escapes as $escape) {
            $end = null;
            foreach ($failed->capped as [$node, $at, $stop]) {
                if ($node === $escape->node && $at === $escape->at) {
                    $end = $stop;

                    break;
                }
            }
            if ($end === null) {
                return null;
            }
            $ends[] = $end;
        }

        return $ends;
    }

    private function cappedRuns(Check $failed, BracketRounds $rounds): ?CappedRuns
    {
        $ends = $this->cappedEnds($failed);
        if ($ends === null) {
            return null;
        }
        $stops = BracketRounds::places($failed->escapes);
        $runs = [];
        $longest = 0;
        foreach ($failed->escapes as $index => $escape) {
            $runs[] = $rounds->run($escape, $ends[$index], $stops);
            $longest = max($longest, count($runs[$index]));
        }

        return $longest < self::LEAST_ROUNDS ? null : new CappedRuns($runs, $longest);
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Check\Node $document
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param bool $lead
     * @param \MarkupCarve\Carve\Writer\Check\Check $failed
     * @param \MarkupCarve\Carve\Writer\Check\BracketRounds $rounds
     *
     * @return 'kept'|'moved'|'stayed'|'refused'
     */
    private function cappedAhead(Node $document, array $group, bool $lead, Check $failed, BracketRounds $rounds): string
    {
        $rounds->add($failed);
        if ($this->cappedWait > 0) {
            $this->cappedWait--;

            return 'stayed';
        }
        $runs = $this->cappedRuns($failed, $rounds);
        if ($runs === null) {
            return 'stayed';
        }
        $good = $this->roundsAhead(new CappedJump($document, $group, $lead, $runs));
        if (is_string($good)) {
            return $good;
        }
        if ($good === 0) {
            $this->cappedWait = $this->cappedBackoff;
            $this->cappedBackoff *= 2;

            return 'stayed';
        }
        $runs->place($this->w, $good, $good + 1);
        $rounds->restart($runs->round($good));
        $this->cappedBackoff = 1;

        return 'moved';
    }

    /**
     * The rounds placed so far, where the parse with them asks for the next one.
     *
     * @return 'kept'|'refused'|int
     */
    private function roundsAhead(CappedJump $jump): string|int
    {
        $good = 0;
        $step = 2;
        $limit = $jump->runs->longest;
        while ($good < $limit) {
            $kept = $this->save();
            $to = min($good + $step, $limit);
            $tried = $this->tryRounds($jump, $good, $to);
            if ($tried === 'kept' || $tried === 'refused') {
                return $tried;
            }
            if ($tried === 'asked') {
                $good = $to;
                $step *= 2;

                continue;
            }
            $this->restore($kept);
            $limit = $to - 1;
            $step = intdiv($limit - $good + 1, 2);
        }

        return $good;
    }

    /**
     * Places the rounds from `$good` to `$to`: `asked` where the parse with them asks for round `$to`.
     *
     * @return 'kept'|'stayed'|'refused'|'asked'
     */
    private function tryRounds(CappedJump $jump, int $good, int $to): string
    {
        $jump->runs->place($this->w, $good, $to);
        $trial = $this->jumpTrial($jump);
        if ($trial === null) {
            return 'refused';
        }
        if ($trial === true) {
            return $this->settleCapped($jump, $good, $to);
        }

        return $this->asksExactly($jump->group, $jump->runs->round($to), $trial) ? 'asked' : 'stayed';
    }

    /**
     * @return \MarkupCarve\Carve\Writer\Check\Check|true|null As `cappedTrial`.
     */
    private function jumpTrial(CappedJump $jump): Check|bool|null
    {
        return $this->cappedTrial($jump->document, $jump->group, $jump->lead);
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
     * A jump that reads back goes down to its first round that does. Where the budget ends on the way, the jump stays.
     *
     * @return 'kept'|'stayed'
     */
    private function settleCapped(CappedJump $jump, int $good, int $to): string
    {
        $verified = $this->save();
        $found = $this->firstReadBack($jump, $good, $to);
        $keep = $found === null ? null : $this->confirmedRound($jump, $good, $found);
        if ($found === null || $keep === null) {
            $this->restore($verified);

            return 'kept';
        }
        if ($keep === false) {
            return 'stayed';
        }
        $jump->runs->place($this->w, $found, $keep);
        $exact = $this->jumpTrial($jump);
        if ($exact === null) {
            $this->restore($verified);
        }

        return $exact === null || $exact === true ? 'kept' : 'stayed';
    }

    /**
     * The first round behind `$good` that reads back, left placed; null where the budget is spent.
     */
    private function firstReadBack(CappedJump $jump, int $good, int $to): ?int
    {
        $low = $good + 1;
        $high = $to;
        $placed = $to;
        while ($low < $high) {
            $middle = $low + intdiv($high - $low, 2);
            $jump->runs->place($this->w, $placed, $middle);
            $placed = $middle;
            $trial = $this->jumpTrial($jump);
            if ($trial === null) {
                return null;
            }
            if ($trial === true) {
                $high = $middle;
            } else {
                $low = $middle + 1;
            }
        }
        $jump->runs->place($this->w, $placed, $low);

        return $low;
    }

    /**
     * The first of the rounds up to `$found` that reads back, where the one before it asks as foretold and false where
     * it does not. Null where the budget is spent.
     */
    private function confirmedRound(CappedJump $jump, int $good, int $found): int|false|null
    {
        for ($keep = $found; $keep > $good + 1; $keep--) {
            $jump->runs->place($this->w, $keep, $keep - 1);
            $before = $this->jumpTrial($jump);
            if ($before === null) {
                return null;
            }
            if ($before !== true) {
                $asked = $this->asksExactly($jump->group, $jump->runs->round($keep - 1), $before);
                $jump->runs->place($this->w, $keep - 1, $found);

                return $asked ? $keep : false;
            }
        }
        $jump->runs->place($this->w, $keep, $found);

        return $keep;
    }
}
