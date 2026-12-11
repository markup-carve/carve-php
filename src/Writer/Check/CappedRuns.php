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
    public function __construct(private readonly array $runs, public readonly int $longest)
    {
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
