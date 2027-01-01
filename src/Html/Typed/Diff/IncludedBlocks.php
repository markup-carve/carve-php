<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed\Diff;

use MarkupCarve\Carve\Ast\Node\IncludeNode;

/**
 * C2-N-075: the blocks of an expanded include stand in its place, at any depth of includes.
 *
 * @internal
 */
final readonly class IncludedBlocks
{
    /**
     * @template T
     *
     * @param list<T> $items
     *
     * @return list<T|\MarkupCarve\Carve\Ast\BlockContent>
     */
    public function of(array $items): array
    {
        $out = [];
        foreach ($items as $item) {
            if ($item instanceof IncludeNode && $item->children !== null) {
                array_push($out, ...$this->of($item->children));
            } else {
                $out[] = $item;
            }
        }

        return $out;
    }
}
