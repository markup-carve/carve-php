<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

/**
 * The blocks of a list that do not read back as they are, in groups between those that do.
 *
 * @internal
 */
final readonly class BlockGaps
{
    public function __construct(private NodeRead $read)
    {
    }

    /**
     * The groups with the blocks that read back in their place. Each keeps its keys.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $readback
     *
     * @return list<array{array<int, \MarkupCarve\Carve\Ast\Node>, array<int, \MarkupCarve\Carve\Ast\Node>}>
     */
    public function between(array $nodes, array $readback): array
    {
        $gaps = [];
        [$from, $to] = [0, 0];
        foreach ([...$this->intact($nodes, $readback), [count($nodes), count($readback)]] as [$at, $target]) {
            if ($at > $from && $target > $to) {
                $gaps[] = [array_slice($nodes, $from, $at - $from, true), array_slice($readback, $to, $target - $to, true)];
            }
            [$from, $to] = [$at + 1, $target + 1];
        }

        return $gaps;
    }

    /**
     * The places of the blocks that read back as they are, in both lists. Of equal blocks, the first stands for the first.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $readback
     *
     * @return list<array{int, int}>
     */
    private function intact(array $nodes, array $readback): array
    {
        $supplied = $this->places($nodes);
        $pairs = [];
        foreach ($this->places($readback) as $key => $targets) {
            // With another number of equal blocks, it is open which one is which.
            if (count($supplied[$key] ?? []) === count($targets)) {
                foreach ($targets as $nth => $target) {
                    $pairs[$supplied[$key][$nth]] = $target;
                }
            }
        }
        ksort($pairs);
        $intact = [];
        $last = -1;
        foreach ($pairs as $at => $target) {
            if ($target > $last) {
                $intact[] = [$at, $target];
                $last = $target;
            }
        }

        return $intact;
    }

    /**
     * The places of the blocks by their characters.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     *
     * @return array<array-key, list<int>>
     */
    private function places(array $nodes): array
    {
        $places = [];
        foreach ($nodes as $at => $node) {
            $run = (new CharacterRun($this->read))->add([$node], '');
            if (!$run->full) {
                $places[implode(' ', $run->codes) . '|' . implode('', $run->kinds) . '|' . implode(' ', $run->signKinds())][] = $at;
            }
        }

        return $places;
    }
}
