<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

/**
 * @phpstan-import-type Saved from \MarkupCarve\Carve\Writer\Check\Round
 * @phpstan-import-type Starts from \MarkupCarve\Carve\Writer\Check\Round
 * @phpstan-import-type Texts from \MarkupCarve\Carve\Writer\Check\Round
 * @internal
 */
trait RoundRules3
{
    /**
     * Adds `escape` to the ascending offsets of its node in `escapes`.
     *
     * @param array<int, list<int>> $escapes
     * @param \MarkupCarve\Carve\Writer\Check\Escape $escape
     */
    public static function insert(array &$escapes, Escape $escape): void
    {
        $id = spl_object_id($escape->node);
        $list = $escapes[$id] ?? [];
        $list[] = $escape->at;
        sort($list);
        $escapes[$id] = $list;
    }
}
