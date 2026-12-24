<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

/**
 * C2-W-010, C2-W-088: a nest whose rescue rounds each ask for the next deeper level takes many levels at once, where the
 * parse of the candidate asks for exactly the round behind them (as `cappedAhead` does for capped brackets).
 *
 * @internal
 */
trait PassesStageBNest
{
    /**
     * Places the rounds that `rounds` foresees as far as a trial confirms them. False where the budget is spent.
     *
     * @param \MarkupCarve\Carve\Writer\Check\Node $document
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param bool $lead
     * @param \MarkupCarve\Carve\Writer\Check\NestRounds $rounds
     * @param bool $byDistance Whether rounds at a fixed distance are foreseen too.
     */
    private function nestAhead(Node $document, array $group, bool $lead, NestRounds $rounds, bool $byDistance): bool
    {
        $next = $rounds->next($byDistance);
        $last = count($next) - 1;
        $good = 0;
        $step = 2;
        while ($step > 0 && $good < $last) {
            $to = min($good + $step, $last);
            $before = $this->save();
            $this->w->roundState()->addEscapes(array_merge(...array_slice($next, $good, $to - $good)));
            $trial = $this->cappedTrial($document, $group, $lead);
            if ($trial === null) {
                return false;
            }
            // A candidate that reads back can hold more escapes than it needs, so the rounds go there one by one.
            if ($trial !== true && $this->asksExactly($group, $next[$to], $trial)) {
                $good = $to;
                $step *= 2;
                $rounds->held();
            } else {
                $this->restore($before);
                $step = intdiv($to - $good, 2);
            }
        }

        return true;
    }
}
