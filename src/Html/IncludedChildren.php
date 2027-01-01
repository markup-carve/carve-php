<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html;

use MarkupCarve\Carve\Ast\NodeType;

/**
 * C2-N-075: the blocks of an expanded include stand in its place, for the array-backed render diff.
 *
 * @internal
 */
final readonly class IncludedChildren
{
    /**
     * With `$apart` the blocks stay apart from those around the include, so a move across its border is a change.
     *
     * @template T
     *
     * @param list<T> $items
     * @param bool $apart
     *
     * @return list<T|array{include:T, blocks:list<T>}>
     */
    public function of(array $items, bool $apart = false): array
    {
        $out = [];
        foreach ($items as $item) {
            $blocks = is_array($item) && ($item['type'] ?? null) === NodeType::IncludeNode->value ? $item['children'] ?? null : null;
            if (is_array($blocks) && $apart) {
                unset($item['children']);
                $out[] = ['include' => $item, 'blocks' => array_values($blocks)];
            } elseif (is_array($blocks)) {
                array_push($out, ...$this->of(array_values($blocks)));
            } else {
                $out[] = $item;
            }
        }

        return $out;
    }
}
