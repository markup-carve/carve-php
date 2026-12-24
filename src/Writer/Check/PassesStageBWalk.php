<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

/**
 * C2-W-088 (carve#8683): a kind rescue whose rounds move forward over a long list of inlines takes them at once, where
 * the parse of the candidate asks for exactly what the round behind them asks for.
 *
 * @internal
 */
trait PassesStageBWalk
{
    /**
     * Places the rounds the windows of `$walks` foresee. False where none stood, null where the budget is spent.
     *
     * @param \MarkupCarve\Carve\Writer\Check\Node $document
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param bool $lead
     * @param \MarkupCarve\Carve\Writer\Check\InlineWalks $walks
     */
    private function walkAhead(Node $document, array $group, bool $lead, InlineWalks $walks): ?bool
    {
        $stops = [];
        $escapes = [];
        foreach ($walks->next() as $track) {
            $windows = new InlineWindows($this->w, $track->list);
            $stop = $windows->last($track->place);
            if ($stop === null || $stop->place - $track->place < InlineWalks::GAIN) {
                continue;
            }
            $stops[] = [$track->list, $stop];
            array_push($escapes, ...$windows->escapes($track->place, $stop));
        }
        if ($stops === []) {
            return false;
        }
        $before = $this->save();
        $this->w->roundState()->addEscapes($this->distinct($escapes));
        $trial = $this->cappedTrial($document, $group, $lead);
        if ($trial === null) {
            return null;
        }
        if ($trial !== true && $this->asksAt($group, $trial, $stops)) {
            $walks->held();

            return true;
        }
        $this->restore($before);

        return false;
    }

    /**
     * Whether the failed parse asks first at the child of each stop, and there for exactly what the stop asks for.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param \MarkupCarve\Carve\Writer\Check\Check $failed
     * @param list<array{\MarkupCarve\Carve\Writer\Check\InlineList, \MarkupCarve\Carve\Writer\Check\InlineStop}> $stops
     */
    private function asksAt(array $group, Check $failed, array $stops): bool
    {
        $asked = $this->requestedEscapes($group, $failed);
        foreach ($stops as [$list, $stop]) {
            $read = $failed->longLists[spl_object_id($list->owner)] ?? null;
            if ($list->firstPlace($asked) !== $stop->place || $read?->leavesNoneBefore($this->w, $stop->place) !== true) {
                return false;
            }
            $here = array_filter($asked, static fn (Escape $escape): bool => $list->placeOf($escape) === $stop->place);
            if (InlineStop::keys($here) !== InlineStop::keys($stop->asked)) {
                return false;
            }
        }

        return true;
    }

    /**
     * One escape per place: a long list can stand in another one.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Escape> $escapes
     *
     * @return list<\MarkupCarve\Carve\Writer\Check\Escape>
     */
    private function distinct(array $escapes): array
    {
        $distinct = [];
        foreach ($escapes as $escape) {
            $distinct[spl_object_id($escape->node) . '.' . $escape->at] = $escape;
        }

        return array_values($distinct);
    }
}
