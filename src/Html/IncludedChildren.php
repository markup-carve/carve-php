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
     * @template T
     *
     * @param list<T> $items
     *
     * @return list<T>
     */
    public function of(array $items): array
    {
        $out = [];
        foreach ($items as $item) {
            $blocks = is_array($item) && ($item['type'] ?? null) === NodeType::IncludeNode->value ? $item['children'] ?? null : null;
            if (is_array($blocks)) {
                array_push($out, ...$this->of(array_values($blocks)));
            } else {
                $out[] = $item;
            }
        }

        return $out;
    }
}
