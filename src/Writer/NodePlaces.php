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

    /**
     * @param \MarkupCarve\Carve\Writer\WrittenLeaf $held
     * @param \MarkupCarve\Carve\Writer\WrittenLeaf $back
     * @param array<string, string> $readings The path in `$back` of what each extension of `$held` with a source reads as.
     */
    public function __construct(
        private readonly WrittenLeaf $held,
        private readonly WrittenLeaf $back,
        private readonly array $readings,
    ) {
    }

    /**
     * The text of what stands in the node at `$path` of the tree, behind the number of its blanks.
     */
    public function heldText(string $path): string
    {
        [$text, $blanks] = $this->held()->in($path);

        return $blanks . ' ' . $text;
    }

    /**
     * The same for a node read back.
     */
    public function backText(string $path): string
    {
        [$text, $blanks] = $this->back()->in($path);

        return $blanks . ' ' . $text;
    }

    /**
     * @param array<string> $held Paths of equal nodes.
     * @param array<string> $back Those of the nodes read back that are equal to them.
     *
     * @return array<string, string> One of `$back` for each of `$held`, as far as there are enough.
     */
    public function pairs(array $held, array $back): array
    {
        if (count($held) === count($back)) {
            return array_combine($held, $back);
        }
        if ($held === [] || $back === []) {
            return [];
        }
        $heldText = $this->held();
        $backText = $this->back();
        $pairs = [];
        foreach (self::SIZES as [$before, $behind]) {
            $places = [];
            foreach ($held as $path) {
                $places[$heldText->around($path, $before, $behind)][] = $path;
            }
            $places = array_map(array_reverse(...), $places);
            foreach ($back as $at => $path) {
                $beside = $backText->around($path, $before, $behind);
                if (($places[$beside] ?? []) !== []) {
                    $pairs[array_pop($places[$beside])] = $path;
                    unset($back[$at]);
                }
            }
            $held = array_filter($held, static fn (string $path): bool => !isset($pairs[$path]));
            if ($held === [] || $back === []) {
                return $pairs;
            }
        }
        $count = min(count($held), count($back));

        return $pairs + array_combine(array_slice($held, 0, $count), array_slice($back, 0, $count));
    }

    private function held(): LeafText
    {
        return $this->heldText ??= new LeafText($this->held, array_map($this->back()->in(...), $this->readings));
    }

    private function back(): LeafText
    {
        return $this->backText ??= new LeafText($this->back);
    }
}
