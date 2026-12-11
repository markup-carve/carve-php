<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

/**
 * The escapes that successive failed C2-W-088 rounds can request behind C2-I-118.
 *
 * @internal
 */
final class CappedRuns
{
    /**
     * @param list<array{\MarkupCarve\Carve\Writer\Check\Node, list<int>}> $runs
     * @param int $longest
     */
    private function __construct(private readonly array $runs, public readonly int $longest)
    {
    }

    public static function from(WriterState $w, Check $failed): ?self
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
            $held = array_fill_keys($w->escapesOf($node), true);
            $offsets = [$escape->at];
            $value = $node->value ?? '';
            for ($at = strpos($value, '[', $escape->at + 1); $at !== false && $at < $stop; $at = strpos($value, '[', $at + 1)) {
                if (!isset($held[$at])) {
                    $offsets[] = $at;
                }
            }
            $longest = max($longest, count($offsets));
            $runs[] = [$node, $offsets];
        }

        return new self($runs, $longest);
    }

    /**
     * @return list<\MarkupCarve\Carve\Writer\Check\Escape>
     */
    public function round(int $at): array
    {
        $escapes = [];
        foreach ($this->runs as [$node, $offsets]) {
            if (isset($offsets[$at])) {
                $escapes[] = new Escape($node, $offsets[$at]);
            }
        }

        return $escapes;
    }

    public function place(WriterState $w, int $from, int $to): void
    {
        $moved = [];
        for ($at = min($from, $to); $at < max($from, $to); $at++) {
            array_push($moved, ...$this->round($at));
        }
        if ($to > $from) {
            $w->roundState()->addEscapes($moved);
        } else {
            foreach ($moved as $escape) {
                $w->roundState()->removeEscape($escape);
            }
        }
    }
}
