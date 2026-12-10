<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use Closure;

/**
 * C2-W-088, C2-W-133 (carve-js write-passes.ts): the passes of one group repair start again and again from the same
 * saved state. A pass whose state and the switches it read are those of an earlier pass of the same repair takes that
 * pass's result instead of running its rounds again. It is charged the parses a rerun would make, and where the
 * recorded work would pass the limit it runs.
 *
 * The snapshot holds the fields of `WriterState` and `Shared` a pass decides (carve-js `state`); `linkPlaced` is only
 * added to (`added`), `kindRounds` is the mode, and `closerKinds`, `wholeTrials`, `trialLog` and `trialsRetested` are
 * the switches a pass may leave unread. A field added to either class that a pass changes must be placed here.
 *
 * @internal
 */
final class PassMemo
{
    /**
     * @var int The switches of a pass that a recorded pass may have left unread (`PassTrace::$reads`).
     */
    public const READ_CLOSER_KINDS = 1;

    /**
     * @var int
     */
    public const READ_WHOLE_TRIALS = 2;

    /**
     * @var int
     */
    public const READ_TRIAL_LOG = 4;

    /**
     * @var int The trials of one pass that are kept for a test; a pass with more runs again.
     */
    public const MAX_WHOLE_TESTS = 8;

    /**
     * @var list<\MarkupCarve\Carve\Writer\Check\PassRecord> The passes this group repair ran.
     */
    private array $records = [];

    /**
     * Runs one pass of the rounds, or another step of the repair, through the memo. `run` returns whether the pass
     * reached a limit of C2-W-133; such a pass is not recorded, since its result depends on the limit left.
     *
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param string $step
     * @param \Closure(): bool $run
     */
    public function memoPass(WriterState $w, string $step, Closure $run): void
    {
        $start = PassState::take($w);
        foreach ($this->records as $record) {
            if ($record->step === $step && $this->matches($w, $record, $start) && $w->passMemoState()->fits($record)) {
                $w->passMemoState()->replay($record, $start);

                return;
            }
        }
        $outer = $w->pass;
        $chars = $w->shared->chars;
        $trialLog = $w->trialLog;
        $trialsRetested = $w->trialsRetested;
        $linkPlaced = $w->linkPlaced;
        $kindRounds = $w->kindRounds;
        $budget = $w->shared->limit;
        $trace = new PassTrace();
        $w->pass = $trace;
        try {
            $limited = $run();
            if (!$limited) {
                $this->records[] = new PassRecord(
                    $step,
                    $kindRounds,
                    $w->closerKinds,
                    $w->wholeTrials,
                    $trialLog,
                    $trialsRetested,
                    $w->trialsRetested,
                    $start,
                    PassState::take($w),
                    $trace,
                    self::addedSince($linkPlaced, $w->linkPlaced),
                    $w->shared->chars - $chars,
                    $budget,
                );
            }
        } finally {
            if ($outer !== null) {
                self::mergeTrace($outer, $trace);
            }
            $w->pass = $outer;
        }
    }

    /**
     * A step run inside another reports to it too.
     */
    private static function mergeTrace(PassTrace $outer, PassTrace $inner): void
    {
        $outer->reads |= $inner->reads;
        $logged = count($outer->logged);
        array_push($outer->logged, ...$inner->logged);
        foreach ($inner->checks as $at) {
            $outer->checks[] = $at + $logged;
        }
        array_push($outer->charges, ...$inner->charges);
        $outer->skipped[0] += $inner->skipped[0];
        $outer->skipped[1] += $inner->skipped[1];
        $outer->braced += $inner->braced;
        $outer->wholeTests = $outer->wholeTests === null || $inner->wholeTests === null
            ? null
            : [...$outer->wholeTests, ...$inner->wholeTests];
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param \MarkupCarve\Carve\Writer\Check\PassRecord $record
     * @param \MarkupCarve\Carve\Writer\Check\PassState $start
     */
    private function matches(WriterState $w, PassRecord $record, PassState $start): bool
    {
        if ($record->kindRounds !== $w->kindRounds) {
            return false;
        }
        $reads = $record->trace->reads;
        if (($reads & self::READ_CLOSER_KINDS) !== 0 && $record->closerKinds !== $w->closerKinds) {
            return false;
        }
        $whole = ($reads & self::READ_WHOLE_TRIALS) !== 0 && $record->wholeTrials !== $w->wholeTrials;
        if ($whole && (!$w->wholeTrials || $record->trace->wholeTests === null)) {
            return false;
        }
        if (
            ($reads & self::READ_TRIAL_LOG) !== 0
            && ($record->trialsRetested !== $w->trialsRetested || !self::same($record->trialLog, $w->trialLog))
        ) {
            return false;
        }
        if ($record->trace->checks !== [] && !$w->passMemoState()->closedAtChecks($record)) {
            return false;
        }

        return self::sameStart($record, $start) && (!$whole || $w->passMemoState()->wholeStandsIn($record));
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Check\PassRecord $record
     * @param \MarkupCarve\Carve\Writer\Check\PassState $start
     */
    private static function sameStart(PassRecord $record, PassState $start): bool
    {
        $fields = $start->fields();
        foreach ($record->start->fields() as $at => $value) {
            if ($at !== PassState::BRACED && !self::same($value, $fields[$at])) {
                return false;
            }
        }

        return self::same($record->start->bracedAnyway, $start->bracedAnyway) || self::bracedFits($record, $start);
    }

    /**
     * `bracedAnyway` only grows, and a pass after another starts with the pairs that one braced. Its rounds are those
     * of the record where the start holds every member the record's start held, and each further one is a node the
     * recorded pass never found absent: no read or comparison then differs.
     *
     * @param \MarkupCarve\Carve\Writer\Check\PassRecord $record
     * @param \MarkupCarve\Carve\Writer\Check\PassState $start
     */
    private static function bracedFits(PassRecord $record, PassState $start): bool
    {
        $recorded = $record->start->bracedAnyway;
        $held = $start->bracedAnyway;
        if (array_diff_key($recorded, $held) !== []) {
            return false;
        }

        return array_intersect_key(array_diff_key($held, $recorded), $record->trace->braced) === [];
    }

    /**
     * @param array<int, array<int, true>> $before
     * @param array<int, array<int, true>> $after
     *
     * @return array<int, list<int>>
     */
    private static function addedSince(array $before, array $after): array
    {
        $added = [];
        foreach ($after as $id => $offsets) {
            $fresh = array_keys(array_diff_key($offsets, $before[$id] ?? []));
            if ($fresh !== []) {
                $added[$id] = $fresh;
            }
        }

        return $added;
    }

    /**
     * Whether two snapshots hold the same state beside the fields `isAsked` puts back after its trials, which
     * `givesTree` may leave changed (`escapes`, `escaped`, `lines`, `starts`).
     *
     * @param \MarkupCarve\Carve\Writer\Check\PassState $a
     * @param \MarkupCarve\Carve\Writer\Check\PassState $b
     */
    public static function sameBesideTrial(PassState $a, PassState $b): bool
    {
        $fields = $b->fields();
        foreach ($a->fields() as $at => $value) {
            if (!in_array($at, PassState::TRIAL_FIELDS, true) && !self::same($value, $fields[$at])) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether two copies are the same: arrays by their keys and items (a list in order, a map by key in any order),
     * attempts and escapes by value, nodes and trees by identity.
     */
    public static function same(mixed $a, mixed $b): bool
    {
        if ($a === $b) {
            return true;
        }
        if (is_array($a) && is_array($b)) {
            if (count($a) !== count($b)) {
                return false;
            }
            foreach ($a as $key => $item) {
                if (!array_key_exists($key, $b) || !self::same($item, $b[$key])) {
                    return false;
                }
            }

            return true;
        }
        if ($a instanceof Escape && $b instanceof Escape) {
            return $a->node === $b->node && $a->at === $b->at;
        }
        if ($a instanceof Attempt && $b instanceof Attempt) {
            return $a->step === $b->step && $a->node === $b->node && self::same($a->escapes, $b->escapes);
        }

        return false;
    }
}
