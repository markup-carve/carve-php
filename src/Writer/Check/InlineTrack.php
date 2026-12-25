<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

/**
 * Where the rounds of a kind rescue stand in one list: the first child the last round asked at, and the rounds before
 * it that moved forward to it.
 *
 * @internal
 */
final class InlineTrack
{
    /**
     * @param \MarkupCarve\Carve\Writer\Check\InlineList $list
     * @param int $place
     * @param int $followed
     * @param bool $walks Whether enough rounds moved forward, however often a jump failed since.
     */
    public function __construct(
        public readonly InlineList $list,
        public readonly int $place,
        public readonly int $followed,
        public readonly bool $walks,
    ) {
    }

    /**
     * The first of these rounds that ask only for kinds `$steps`, the rounds before them, asked for.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Escape> $steps
     * @param list<list<\MarkupCarve\Carve\Writer\Check\Escape>> $rounds
     *
     * @return list<list<\MarkupCarve\Carve\Writer\Check\Escape>>
     */
    public function alike(array $steps, array $rounds): array
    {
        $kinds = [];
        foreach ($steps as $escape) {
            $kinds[$this->list->kindOf($escape->node, $escape->at)] = true;
        }
        foreach ($rounds as $at => $round) {
            foreach ($round as $escape) {
                if (!isset($kinds[$this->list->kindOf($escape->node, $escape->at)])) {
                    return array_slice($rounds, 0, $at);
                }
            }
        }

        return $rounds;
    }
}
