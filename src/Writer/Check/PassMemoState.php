<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use Closure;

/**
 * The writer state's side of the pass memo (C2-W-133): the trial log, the parse charges and the whole-group tests a
 * recorded pass replays.
 *
 * @internal
 */
final class PassMemoState
{
    public function __construct(private readonly WriterState $w)
    {
    }

    /**
     * C2-W-125: a pass without `wholeTrials` stands in for one with it where each trial it read the switch for gives
     * no tree and leaves the writer as `isAsked` puts it back: the pass with the switch then runs the same rounds.
     */
    public function wholeStandsIn(PassRecord $record): bool
    {
        if (!$this->w->wholeTrials || $record->wholeTrials) {
            return false;
        }
        if (!$record->wholeTaken) {
            $record->whole = $this->runWholeTests($record->trace->wholeTests);
            $record->wholeTaken = true;
        }

        return $record->whole !== null;
    }

    /**
     * Keeps a trial a pass without `wholeTrials` read the switch for, with the writer as it stands.
     *
     * @param \Closure(): bool $gives
     */
    public function noteWholeTest(Closure $gives): void
    {
        $pass = $this->w->pass;
        if ($pass === null || $pass->wholeTests === null) {
            return;
        }
        if (count($pass->wholeTests) >= PassMemo::MAX_WHOLE_TESTS) {
            $pass->wholeTests = null;

            return;
        }
        $w = $this->w;
        $pass->wholeTests[] = new WholeTest(PassState::take($w), $w->linkPlaced, [$w->shared->parses, $w->shared->chars], $gives);
    }

    /**
     * Runs `givesTree` for each kept trial from the writer as it stood there, on a parse cache and trace of its own,
     * and puts the writer back. The parses it made, or null where a trial gives the tree or changes the writer.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\WholeTest>|null $tests
     *
     * @return list<array{string, bool, bool}>|null
     */
    private function runWholeTests(?array $tests): ?array
    {
        $w = $this->w;
        if ($tests === null) {
            return null;
        }
        if ($tests === []) {
            return [];
        }
        $current = PassState::take($w);
        $linkPlaced = $w->linkPlaced;
        $cache = $w->shared->parseCache;
        $pass = $w->pass;
        $work = [$w->shared->parses, $w->shared->chars];
        $charges = [];
        try {
            foreach ($tests as $test) {
                $test->state->restore($w);
                $w->linkPlaced = $test->linkPlaced;
                [$w->shared->parses, $w->shared->chars] = $test->work;
                $w->shared->parseCache = new ParseCache($cache->kept);
                $trace = new PassTrace();
                $w->pass = $trace;
                $idle = !($test->gives)() && !$w->exhausted()
                    && PassMemo::sameBesideTrial($test->state, PassState::take($w))
                    && PassMemo::same($test->linkPlaced, $w->linkPlaced);
                if (!$idle) {
                    return null;
                }
                array_push($charges, ...$trace->charges);
            }

            return $charges;
        } finally {
            $current->restore($w);
            $w->linkPlaced = $linkPlaced;
            [$w->shared->parses, $w->shared->chars] = $work;
            $w->shared->parseCache = $cache;
            $w->pass = $pass;
        }
    }

    /**
     * Puts the writer where the recorded pass left it, with what the pass added and charged.
     *
     * @param \MarkupCarve\Carve\Writer\Check\PassRecord $known
     * @param \MarkupCarve\Carve\Writer\Check\PassState $start
     */
    public function replay(PassRecord $known, PassState $start): void
    {
        $whole = $this->wholeStandsIn($known);
        $known->end->restore($this->w);
        // The members the start holds beyond the record's are members the pass never found absent (`bracedFits`).
        $this->w->bracedAnyway += $start->bracedAnyway;
        if ($this->w->pass !== null) {
            $this->w->pass->braced += $known->trace->braced;
        }
        foreach ($known->placed as $id => $offsets) {
            foreach ($offsets as $at) {
                $this->w->linkPlaced[$id][$at] = true;
            }
        }
        foreach ($known->trace->logged as $trials) {
            $this->logTrials($trials);
        }
        $this->w->trialsRetested = $known->retested;
        // The parses the pass would make again are charged as `parseChunk` charges them; a kept tree makes none.
        foreach ($known->trace->charges as [$source, $parsed, $cacheable]) {
            $this->chargeParse($source, $parsed, $cacheable);
        }
        if ($whole) {
            foreach ($known->whole ?? [] as [$source, $parsed, $cacheable]) {
                $this->chargeParse($source, $parsed, $cacheable);
            }
        }
        $this->w->shared->parses += $known->trace->skipped[0];
        $this->w->shared->chars += $known->trace->skipped[1];
    }

    /**
     * C2-W-133: what `parseChunk` charges for `source` where a replayed pass of the repair stands for the parse. `parsed`
     * is whether that parse made a tree the cache could keep; the tree is parsed again only where the cache keeps it, so a
     * long chain of rounds does not hold a tree per round.
     */
    public function chargeParse(string $source, bool $parsed, bool $cacheable): void
    {
        $w = $this->w;
        $cache = $w->shared->parseCache;
        $known = $cacheable && array_key_exists($source, $cache->trees);
        if ($known && $cache->trees[$source] !== null) {
            return;
        }
        if (!$known) {
            $w->shared->parses++;
            $w->shared->chars += strlen($source);
        }
        if ($cacheable && $parsed) {
            $cache->remember($source, static fn (): Node => Compare::sourceTree($w, $source), $known);
        }
    }

    /**
     * Records a parse that a pass of the repair makes, for a pass that stands in for it; the index of the charge.
     */
    public function noteCharge(string $source, bool $cacheable): ?int
    {
        if ($this->w->pass === null) {
            return null;
        }
        $this->w->pass->charges[] = [$source, false, $cacheable];

        return count($this->w->pass->charges) - 1;
    }

    /**
     * A short tree that `parseChunk` keeps is kept for the pass that stands in for this one too.
     */
    public function keepCharged(?int $charge, bool $cacheable): void
    {
        if ($charge !== null && $cacheable && $this->w->pass !== null && isset($this->w->pass->charges[$charge])) {
            $this->w->pass->charges[$charge][1] = true;
        }
    }

    /**
     * A log that is none, retested or past its cap stays closed to a retest whatever is logged after. Whether the log
     * of `w` would be closed at each check of the recorded pass: it grows by the trials the pass logged before it.
     */
    public function closedAtChecks(PassRecord $record): bool
    {
        $saved = $this->w->trialLog;
        if ($saved === null || $this->w->trialsRetested) {
            return true;
        }
        try {
            $logged = 0;
            foreach ($record->trace->checks as $check) {
                for (; $logged < $check; $logged++) {
                    $this->logInto($record->trace->logged[$logged]);
                }
                if (count($this->w->trialLog ?? []) <= Round::MAX_RETESTED_TRIALS) {
                    return false;
                }
            }

            return true;
        } finally {
            $this->w->trialLog = $saved;
        }
    }

    /**
     * Notes a check that found the trial log closed to a retest.
     */
    public function noteLogClosed(): void
    {
        if ($this->w->pass !== null) {
            $this->w->pass->checks[] = count($this->w->pass->logged);
        }
    }

    /**
     * Whether the recorded work fits what the limit of the repair leaves, so the rounds would not have stopped early.
     */
    public function fits(PassRecord $record): bool
    {
        $whole = 0;
        if ($this->wholeStandsIn($record)) {
            foreach ($record->whole ?? [] as [$source]) {
                $whole += strlen($source);
            }
        }

        return $record->budget === PHP_INT_MAX || $this->w->shared->chars + $record->chars + $whole <= $record->budget;
    }

    /**
     * The trials a pass hands to `logTrials`, in its order: a replayed pass logs them into the log of the pass it
     * stands for.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Escape> $trials
     */
    private function noteLogged(array $trials): void
    {
        if ($this->w->pass !== null) {
            $this->w->pass->logged[] = $trials;
        }
    }

    /**
     * Notes that the pass read one of its switches (`READ_*`).
     */
    public function noteRead(int $read): void
    {
        if ($this->w->pass !== null) {
            $this->w->pass->reads |= $read;
        }
    }

    /**
     * Records each trial and escape a `wholeTrials` pass asks for once, in the order the rounds asked for it.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Escape> $trials
     */
    public function logTrials(array $trials): void
    {
        $this->noteLogged($trials);
        $this->logInto($trials);
    }

    /**
     * Adds the trials to the log of a `wholeTrials` pass, each once, up to its cap.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Escape> $trials
     */
    private function logInto(array $trials): void
    {
        if ($this->w->trialLog === null) {
            return;
        }
        foreach ($trials as $trial) {
            // Past the cap the pass is not retested, so the log stops growing and stays short.
            if (count($this->w->trialLog) > Round::MAX_RETESTED_TRIALS) {
                return;
            }
            $known = false;
            foreach ($this->w->trialLog as $entry) {
                if ($entry->node === $trial->node && $entry->at === $trial->at) {
                    $known = true;

                    break;
                }
            }
            if (!$known) {
                $this->w->trialLog[] = $trial;
            }
        }
    }
}
