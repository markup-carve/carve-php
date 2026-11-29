<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

final class Chain
{
    private ?Escape $last = null;

    /**
     * @var list<\MarkupCarve\Carve\Writer\Check\Escape>
     */
    private array $candidates = [];

    private int $next = 0;

    private int $size = 0;

    private ?ChainBatch $batch = null;

    private int $wasted = 0;

    private int $saved = 0;

    public function watch(WriterState $w): ?PassState
    {
        return $this->last !== null || $this->batch !== null ? PassState::take($w) : null;
    }

    /**
     * Accepts or takes back a batch after its confirming round. False means retry from the restored state.
     *
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param list<string> $recent
     * @param array<string, true> $seen
     * @param bool $settled
     * @param \MarkupCarve\Carve\Writer\Check\ChainStep $step
     * @param \MarkupCarve\Carve\Writer\Check\PassState|null $before
     * @param int $round
     */
    public function advance(
        WriterState $w,
        array $group,
        array &$recent,
        array &$seen,
        int &$round,
        ?PassState $before,
        ChainStep $step,
        bool $settled,
    ): bool {
        $pure = $settled && self::chainStep($w, $step, $before);
        if ($this->batch !== null) {
            $batch = $this->batch;
            $expected = $this->candidates[$batch->from + $batch->size] ?? null;
            if (
                $pure && $expected !== null && self::sameEscape($step->escape, $expected)
                && $step->source === $batch->source + $batch->size
            ) {
                $this->saved += $batch->charged;
                $this->batch = null;
                $this->next = $batch->from + $batch->size + 1;
                $this->size = $batch->size * 2;
                $this->last = $step->escape;
                $this->startBatch($w, $recent, $seen, $round, $step);

                return true;
            }
            $this->takeBack($w, $recent, $seen, $round, $batch);
            $this->size = $batch->size >> 1;
            $this->next = $batch->from;
            if ($this->size > 0) {
                $step->source = $batch->source - 1;
                $step->written = $step->source - $batch->margin;
                $this->startBatch($w, $recent, $seen, $round, $step, $batch->pattern);
            } else {
                $this->last = null;
            }

            return false;
        }
        if (!$pure) {
            $this->last = null;

            return true;
        }
        if ($before === null || $this->last === null) {
            $this->last = $step->escape;

            return true;
        }
        $escape = $step->escape;
        if ($escape === null) {
            return true;
        }
        $this->candidates = self::openersBefore($w, $group, $escape);
        $this->next = 0;
        $this->size = 2;
        $this->last = $step->escape;
        $this->startBatch($w, $recent, $seen, $round, $step);

        return true;
    }

    private static function chainStep(WriterState $w, ChainStep $step, ?PassState $before): bool
    {
        $escape = $step->escape;
        $pass = $w->pass;
        if ($escape === null || $pass === null) {
            return false;
        }
        if ($w->shared->parses !== $step->parses + 1 || $w->shared->chars !== $step->chars + $step->source) {
            return false;
        }
        if (count($pass->checks) !== $step->checks) {
            return false;
        }
        foreach (array_slice($pass->logged, $step->logged) as $entry) {
            if (count($entry) > 1 || (count($entry) === 1 && !self::sameEscape($entry[0], $escape))) {
                return false;
            }
        }
        if ($before === null) {
            return true;
        }
        if (!PassState::sameBesideRound($w, $before, PassState::take($w))) {
            return false;
        }

        return self::addedOnly($before->escapes, $w->escapes, $escape);
    }

    /**
     * @param array<int, list<int>> $before
     * @param array<int, list<int>> $after
     * @param \MarkupCarve\Carve\Writer\Check\Escape $escape
     */
    private static function addedOnly(array $before, array $after, Escape $escape): bool
    {
        $id = spl_object_id($escape->node);
        if (count($after) !== count($before) + (isset($before[$id]) ? 0 : 1)) {
            return false;
        }
        foreach ($after as $text => $offsets) {
            $had = $before[$text] ?? [];
            if ($text !== $id) {
                if ($had !== $offsets) {
                    return false;
                }
            } elseif (
                count($offsets) !== count($had) + 1 || !in_array($escape->at, $offsets, true)
                || array_diff($had, $offsets) !== []
            ) {
                return false;
            }
        }

        return true;
    }

    private static function sameEscape(?Escape $a, Escape $b): bool
    {
        return $a !== null && $a->node === $b->node && $a->at === $b->at;
    }

    /**
     * @return list<bool>
     */
    private static function loggedPattern(WriterState $w, ChainStep $step): array
    {
        $pass = $w->pass;

        return array_map(
            static fn (array $entry): bool => count($entry) === 1,
            array_slice($pass === null ? [] : $pass->logged, $step->logged),
        );
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param list<string> $recent
     * @param array<string, true> $seen
     * @param \MarkupCarve\Carve\Writer\Check\ChainStep $step
     * @param int $round
     * @param list<bool>|null $pattern
     */
    private function startBatch(
        WriterState $w,
        array &$recent,
        array &$seen,
        int &$round,
        ChainStep $step,
        ?array $pattern = null,
    ): void {
        $size = min($this->size, count($this->candidates) - $this->next - 1);
        $source = $step->source + 1;
        $margin = $step->source - $step->written;
        while (
            $size > 0 && (
                $w->shared->chars + self::charge($size + 1, $source) > $w->shared->limit
                || $w->shared->rewritten + self::charge($size + 1, $source - $margin) > $w->shared->limit
                || $round + $size + 1 >= 8192
            )
        ) {
            $size >>= 1;
        }
        if ($size <= 0 || $this->wasted > $this->saved + 4 * $source || $w->pass === null) {
            $this->batch = null;

            return;
        }
        $pass = $w->pass;
        $pattern ??= self::loggedPattern($w, $step);
        $charged = self::charge($size, $source);
        $this->batch = new ChainBatch(
            PassState::take($w),
            $recent,
            $seen,
            $round,
            $w->shared->chars,
            $w->shared->rewritten,
            $w->shared->parses,
            count($pass->logged),
            count($pass->checks),
            count($pass->charges),
            $pass->skipped,
            $w->linkPlaced,
            $pass->braced,
            $w->trialLog,
            $w->trialsRetested,
            $this->next,
            $size,
            $source,
            $margin,
            $pattern,
            $charged,
        );
        $placed = array_slice($this->candidates, $this->next, $size);
        Round::addEscapes($w, $placed);
        $round += $size;
        $w->shared->parses += $size;
        $w->shared->chars += $charged;
        $w->shared->rewritten += self::charge($size, $source - $margin);
        $pass->skipped[0] += $size;
        $pass->skipped[1] += $charged;
        foreach ($placed as $escape) {
            foreach ($pattern as $holds) {
                PassMemo::logTrials($w, $holds ? [$escape] : []);
            }
        }
    }

    private static function charge(int $count, int $base): int
    {
        return $count * $base + intdiv($count * ($count - 1), 2);
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param list<string> $recent
     * @param array<string, true> $seen
     * @param \MarkupCarve\Carve\Writer\Check\ChainBatch $batch
     * @param int $round
     */
    private function takeBack(WriterState $w, array &$recent, array &$seen, int &$round, ChainBatch $batch): void
    {
        $this->wasted += $w->shared->chars - $batch->chars;
        $batch->state->restore($w);
        $recent = $batch->recent;
        $seen = $batch->seen;
        $round = $batch->round;
        $w->shared->chars = $batch->chars;
        $w->shared->rewritten = $batch->rewritten;
        $w->shared->parses = $batch->parses;
        $pass = $w->pass;
        if ($pass !== null) {
            $pass->logged = array_slice($pass->logged, 0, $batch->logged);
            $pass->checks = array_slice($pass->checks, 0, $batch->checks);
            $pass->charges = array_slice($pass->charges, 0, $batch->charges);
            $pass->skipped = $batch->skipped;
            $pass->braced = $batch->braced;
        }
        $w->linkPlaced = $batch->linkPlaced;
        $w->trialLog = $batch->trialLog;
        $w->trialsRetested = $batch->trialsRetested;
        $this->batch = null;
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param \MarkupCarve\Carve\Writer\Check\Escape $escape
     *
     * @return list<\MarkupCarve\Carve\Writer\Check\Escape>
     */
    private static function openersBefore(WriterState $w, array $group, Escape $escape): array
    {
        /** @var list<\MarkupCarve\Carve\Writer\Check\Node> $texts */
        $texts = [];
        /** @param list<\MarkupCarve\Carve\Writer\Check\Node> $nodes */
        $collect = static function (array $nodes) use (&$collect, &$texts, $escape): bool {
            foreach ($nodes as $node) {
                if ($node->type === 'text') {
                    $texts[] = $node;
                    if ($node === $escape->node) {
                        return true;
                    }
                }
                $slots = $node->slotLists();
                if (isset($slots['title'])) {
                    $title = $slots['title'];
                    unset($slots['title']);
                    $slots = ['title' => $title] + $slots;
                }
                foreach ($slots as $children) {
                    if ($collect($children)) {
                        return true;
                    }
                }
            }

            return false;
        };
        if (!$collect($group)) {
            return [];
        }
        $openers = [];
        $depth = 0;
        for ($k = count($texts) - 1; $k >= 0; $k--) {
            $text = $texts[$k];
            $escaped = array_fill_keys($w->escapesOf($text), true);
            $value = $text->value ?? '';
            for ($i = ($text === $escape->node ? $escape->at : strlen($value)) - 1; $i >= 0; $i--) {
                $char = $value[$i];
                if (($char !== '[' && $char !== ']') || isset($escaped[$i])) {
                    continue;
                }
                if ($char === ']') {
                    $depth++;
                } elseif ($depth > 0) {
                    $depth--;
                } else {
                    $openers[] = new Escape($text, $i);
                }
            }
        }

        return $openers;
    }
}
