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
     * With `$apart` the blocks stay apart from those around the include, so a move across its border is a change.
     *
     * @template T
     *
     * @param list<T> $items
     *
     * @return list<T|array{include:T, blocks:list<\MarkupCarve\Carve\Ast\BlockContent>}>
     */
    public function apart(array $items): array
    {
        $out = [];
        foreach ($items as $item) {
            $out[] = $item instanceof IncludeNode && $item->children !== null
                ? ['include' => $item, 'blocks' => $item->children] : $item;
        }

        return $out;
    }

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
