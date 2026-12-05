<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

/**
 * Helpers moved from the owning parser or writer to keep that class focused.
 *
 * @internal
 */
trait RoundIdleTrials
{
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
                if ($node->type === 'text' || $node->isBreak()) {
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
}
