<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

/**
 * carve#8675: the rounds of a kind rescue (C2-W-088) that walk back over the braces of missing nodes, one brace of each
 * node per round, and the rounds that continue them.
 *
 * @internal
 */
final class BraceWalk
{
    /**
     * @var int The rounds that must continue the one before them until the walk is foreseen.
     */
    private const FOLLOWED = 2;

    /**
     * @var array<int, \MarkupCarve\Carve\Writer\Check\BraceStream> The streams of the last round by the id of their node.
     */
    private array $streams = [];

    private int $followed = 0;

    private int $needed = self::FOLLOWED;

    /**
     * @param list<\MarkupCarve\Carve\Writer\Check\Escape> $escapes The escapes the round placed.
     * @param array<int, \MarkupCarve\Carve\Writer\Check\BraceStream> $recorded The streams its comparison found.
     */
    public function add(array $escapes, array $recorded): void
    {
        $streams = [];
        $follows = $escapes !== [];
        foreach ($escapes as $escape) {
            $stream = $recorded[spl_object_id($escape)] ?? null;
            if ($stream === null) {
                $streams = [];
                $follows = false;

                break;
            }
            $id = spl_object_id($stream->owner);
            $follows = $follows && isset($this->streams[$id]) && $stream->continues($this->streams[$id]);
            $streams[$id] = $stream;
        }
        $this->followed = $follows ? $this->followed + 1 : 0;
        $this->streams = $streams;
    }

    /**
     * The coming rounds up to the end of the shortest stream: past it no parse would confirm the last braces of that
     * stream. The next call waits for twice as many rounds unless `held` is called.
     *
     * @return list<list<\MarkupCarve\Carve\Writer\Check\Escape>>
     */
    public function next(Compare $compare): array
    {
        if ($this->followed < $this->needed) {
            return [];
        }
        $rounds = [];
        $end = PHP_INT_MAX;
        foreach ($this->streams as $stream) {
            $at = 0;
            foreach ($stream->braces($compare) as $brace) {
                if ($at === $end) {
                    break;
                }
                $rounds[$at++][] = $brace;
            }
            $end = $at;
        }
        $rounds = array_slice($rounds, 0, $end);
        if (count($rounds) < 2) {
            return [];
        }
        $this->followed = 0;
        $this->needed *= 2;

        return $rounds;
    }

    /**
     * A jump over the rounds of `next` stood.
     */
    public function held(): void
    {
        $this->needed = self::FOLLOWED;
    }
}
