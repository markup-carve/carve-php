<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use MarkupCarve\Carve\Generated\WriterInline as Atom;

/**
 * C2-W-088 (carve#8035): the `[` and `]` of one text that a kind rescue round would otherwise free one per round, so
 * a text of nested literal links took one round per bracket.
 *
 * @internal
 */
final class BracketChains
{
    /**
     * @var int
     */
    private const DEPTH_CAP = 200;

    /**
     * @var array<string, true>
     */
    private const OPENING = ['link' => true, 'image' => true, 'span' => true, 'inline_footnote' => true, 'inline_extension' => true];

    private readonly Compare $compare;

    public function __construct(private readonly Check $failed)
    {
        $this->compare = $failed->compare();
    }

    /**
     * Behind an escaped `]` that closed a bracket early, each later `]` of its text closes the same bracket once the
     * one before it is escaped: all of them up to the first unescaped `[` of that text.
     *
     * @return list<\MarkupCarve\Carve\Writer\Check\Escape>
     */
    public function laterClosers(): array
    {
        $first = [];
        foreach ($this->failed->closers as $closer) {
            $id = spl_object_id($closer->node);
            if (($closer->node->value[$closer->at] ?? '') === Atom::CLOSE && $closer->at < ($first[$id]->at ?? PHP_INT_MAX)) {
                $first[$id] = $closer;
            }
        }
        $later = [];
        foreach ($first as $closer) {
            $value = $closer->node->value ?? '';
            for ($k = $closer->at + 1, $n = strlen($value); $k < $n; $k++) {
                $k += strcspn($value, Atom::OPEN . Atom::CLOSE, $k);
                if ($k >= $n || $this->compare->isEscaped($closer->node, $k)) {
                    continue;
                }
                if ($value[$k] === Atom::OPEN) {
                    break;
                }
                $later[] = new Escape($closer->node, $k);
            }
        }

        return $later;
    }

    /**
     * C2-I-118: where the `[` a round escapes fill every entry the brackets around their text leave below the cap, the
     * unescaped `[` directly behind them found no room and open the same way in the next round. The run is escaped up
     * to its last `[`, which may close a literal pair instead and is left to the rounds.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param list<\MarkupCarve\Carve\Writer\Check\Escape> $round
     *
     * @return list<\MarkupCarve\Carve\Writer\Check\Escape>
     */
    public function cappedOpeners(array $group, array $round): array
    {
        $runs = [];
        foreach ($round as $escape) {
            if (($escape->node->value[$escape->at] ?? '') !== Atom::OPEN) {
                continue;
            }
            $id = spl_object_id($escape->node);
            $runs[$id] ??= [$escape->node, 0, -1];
            $runs[$id][1]++;
            $runs[$id][2] = max($runs[$id][2], $escape->at);
        }
        if ($runs === []) {
            return [];
        }
        $depths = $this->bracketDepths($group, $runs);
        $capped = [];
        foreach ($runs as $id => [$node, $count, $last]) {
            if (($depths[$id] ?? 0) + $count < self::DEPTH_CAP) {
                continue;
            }
            $value = $node->value ?? '';
            $end = $last + 1 + strspn($value, Atom::OPEN, $last + 1);
            for ($k = $last + 1; $k < $end - 1; $k++) {
                if (!$this->compare->isEscaped($node, $k)) {
                    $capped[] = new Escape($node, $k);
                }
            }
        }

        return $capped;
    }

    /**
     * The bracketed nodes around each text of `runs`.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param array<int, array{\MarkupCarve\Carve\Writer\Check\Node, int, int}> $runs
     *
     * @return array<int, int>
     */
    private function bracketDepths(array $group, array $runs): array
    {
        $depths = [];
        $pending = [];
        foreach ($group as $root) {
            $pending[] = [$root, 0];
        }
        while (($item = array_pop($pending)) !== null) {
            [$node, $depth] = $item;
            if (isset($runs[spl_object_id($node)])) {
                $depths[spl_object_id($node)] = $depth;
            }
            $inner = $depth + (isset(self::OPENING[$node->type]) ? 1 : 0);
            foreach ($node->slotLists() as $children) {
                foreach ($children as $child) {
                    $pending[] = [$child, $inner];
                }
            }
        }

        return $depths;
    }
}
