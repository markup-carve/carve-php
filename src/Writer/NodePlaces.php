<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

/**
 * Which of several equal nodes of a leaf stand in the leaf read back: those with the same text beside them.
 *
 * @internal
 */
final class NodePlaces
{
    /**
     * How many bytes before and behind a node are compared, the closest match first. The fixed list keeps the cost linear.
     *
     * @var array<array{int, int}>
     */
    private const SIZES = [[16, 16], [8, 8], [4, 4], [2, 2], [1, 1], [8, 0], [0, 8], [2, 0], [0, 2]];

    private ?LeafText $heldText = null;

    private ?LeafText $backText = null;

    public function __construct(private readonly WrittenLeaf $held, private readonly WrittenLeaf $back)
    {
    }

    /**
     * @param array<string> $held Paths of equal nodes.
     * @param array<string> $back Those of the nodes read back that are equal to them.
     *
     * @return array<string, string> One of `$back` for each of `$held`, as far as there are enough.
     */
    public function pairs(array $held, array $back): array
    {
        if (count($held) <= count($back)) {
            return array_combine($held, array_slice($back, 0, count($held)));
        }
        if ($back === []) {
            return [];
        }
        $this->heldText ??= new LeafText($this->held);
        $this->backText ??= new LeafText($this->back);
        $pairs = [];
        foreach (self::SIZES as [$before, $behind]) {
            $places = [];
            foreach ($held as $path) {
                $places[$this->heldText->around($path, $before, $behind)][] = $path;
            }
            $places = array_map(array_reverse(...), $places);
            foreach ($back as $at => $path) {
                $beside = $this->backText->around($path, $before, $behind);
                if (($places[$beside] ?? []) !== []) {
                    $pairs[array_pop($places[$beside])] = $path;
                    unset($back[$at]);
                }
            }
            if ($back === []) {
                return $pairs;
            }
            $held = array_filter($held, static fn (string $path): bool => !isset($pairs[$path]));
        }

        return $pairs + array_combine(array_slice($held, 0, count($back)), $back);
    }
}
