<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

/**
 * carve#8683: the lists over which the rounds of a kind rescue (C2-W-088) move forward child by child.
 *
 * @internal
 */
final class InlineWalks
{
    /**
     * @var int The rounds that must move forward before the walk is foreseen.
     */
    private const FOLLOWED = 2;

    /**
     * @var int The children a jump must pass to be worth the parse that confirms it.
     */
    public const GAIN = 4;

    /**
     * @var array<int, \MarkupCarve\Carve\Writer\Check\InlineTrack> By the id of the list owner.
     */
    private array $tracks = [];

    private int $needed = self::FOLLOWED;

    /**
     * @param list<\MarkupCarve\Carve\Writer\Check\Escape> $escapes The escapes the round placed.
     * @param array<int, \MarkupCarve\Carve\Writer\Check\InlineList> $lists The long lists its comparison read.
     */
    public function add(array $escapes, array $lists): void
    {
        $tracks = [];
        foreach ($lists as $id => $list) {
            $last = $this->tracks[$id] ?? null;
            if ($last !== null && count($last->list->nodes) === count($list->nodes)) {
                $list = $last->list;
            } else {
                $last = null;
            }
            $list->reread([]);
            $place = $list->firstPlace($escapes);
            if ($place === null) {
                continue;
            }
            $goesOn = $last !== null && $place >= $last->place;
            $kinds = $goesOn ? $last->kinds : [];
            foreach ($escapes as $escape) {
                if ($list->placeOf($escape) !== null) {
                    $kinds[$list->kindOf($escape->node, $escape->at)] = true;
                }
            }
            $followed = $goesOn ? $last->followed + ($place > $last->place ? 1 : 0) : 0;
            $walks = $followed >= self::FOLLOWED || ($goesOn && $last->walks);
            $tracks[$id] = new InlineTrack($list, $place, $followed, $kinds, $walks);
        }
        $this->tracks = $tracks;
    }

    /**
     * The rounds foreseen by distance that can be trusted. Each child of a list has its own repair, so where the rounds
     * walk over one, `InlineTrack::alike` cuts them.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Escape> $steps The rounds they continue.
     * @param list<list<\MarkupCarve\Carve\Writer\Check\Escape>> $rounds
     *
     * @return list<list<\MarkupCarve\Carve\Writer\Check\Escape>>
     */
    public function alike(array $steps, array $rounds): array
    {
        foreach ($this->tracks as $track) {
            if ($track->walks) {
                $rounds = $track->alike($steps, $rounds);
            }
        }

        return $rounds;
    }

    /**
     * The tracks whose coming rounds can be foreseen. The next call waits for twice as many rounds unless `held` is
     * called.
     *
     * @return list<\MarkupCarve\Carve\Writer\Check\InlineTrack>
     */
    public function next(): array
    {
        $next = [];
        foreach ($this->tracks as $track) {
            if ($track->followed >= $this->needed && count($track->list->nodes) - $track->place >= InlineList::LONG) {
                $next[] = $track;
            }
        }
        if ($next !== []) {
            $this->tracks = array_map(
                static function (InlineTrack $track): InlineTrack {
                    return new InlineTrack($track->list, $track->place, 0, $track->kinds, $track->walks);
                },
                $this->tracks,
            );
            $this->needed *= 2;
        }

        return $next;
    }

    /**
     * A jump over the rounds of `next` stood.
     */
    public function held(): void
    {
        $this->needed = self::FOLLOWED;
    }
}
