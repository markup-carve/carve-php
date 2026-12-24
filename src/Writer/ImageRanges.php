<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Image;

/**
 * The images of a positioned tree by the place they are written at. C2-W-097 alone spells the brackets in there.
 *
 * @internal
 */
final readonly class ImageRanges
{
    public function __construct(private NodeRead $read)
    {
    }

    /**
     * @return array<int, array{int, \MarkupCarve\Carve\Ast\Node\Image}> The end and the node of each image by its start,
     *   in source order.
     */
    public function of(Node $root): array
    {
        $found = [];
        $pending = [$root];
        while (($node = array_pop($pending)) !== null) {
            $range = $node instanceof Image ? $this->read->offsets($node) : null;
            if ($node instanceof Image && $range !== null) {
                $found[$range[0]] = [$range[1], $node];
            }
            $caption = $this->read->node($node, 'caption');
            if ($caption !== null) {
                $pending[] = $caption;
            }
            foreach ($this->read->childList($node) as $child) {
                $pending[] = $child;
            }
        }
        ksort($found);

        return $found;
    }

    /**
     * The offsets that do not stand inside an image.
     *
     * @param array<int> $offsets Ascending offsets.
     * @param array<int, array{int, \MarkupCarve\Carve\Ast\Node\Image}> $images
     *
     * @return list<int>
     */
    public function outside(array $offsets, array $images): array
    {
        $out = [];
        $starts = array_keys($images);
        $next = 0;
        $end = 0;
        foreach ($offsets as $at) {
            while (isset($starts[$next]) && $starts[$next] <= $at) {
                $end = max($end, $images[$starts[$next]][0]);
                $next++;
            }
            if ($at >= $end) {
                $out[] = $at;
            }
        }

        return $out;
    }
}
