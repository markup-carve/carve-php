<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use MarkupCarve\Carve\Ast\NodeType;

/**
 * @phpstan-import-type Saved from \MarkupCarve\Carve\Writer\Check\Round
 * @phpstan-import-type Starts from \MarkupCarve\Carve\Writer\Check\Round
 * @phpstan-import-type Texts from \MarkupCarve\Carve\Writer\Check\Round
 * @internal
 */
trait RoundRules3
{
    private static function resetLines(WriterState $w): void
    {
        foreach (array_keys($w->glued) as $id) {
            if (($w->forms[$id] ?? 0) === 1) {
                unset($w->forms[$id]);
            }
        }
        $w->glued = [];
        $w->lines = [];
        $w->starts = [];
    }

    /**
     * The state a trial test writes over, to restore after it.
     *
     * @phpstan-return Saved
     */
    private static function save(WriterState $w): array
    {
        return ['escapes' => $w->escapes, 'escaped' => $w->escaped, 'lines' => $w->lines, 'starts' => $w->starts];
    }

    /**
     * @phpstan-param Saved $saved
     */
    private static function restore(WriterState $w, array $saved): void
    {
        $w->escapes = $saved['escapes'];
        $w->escaped = $saved['escaped'];
        $w->lines = $saved['lines'];
        $w->starts = $saved['starts'];
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param array<int, list<int>> $escapes
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     */
    private static function useEscapes(WriterState $w, array $escapes, array $group): void
    {
        $w->escapes = $escapes;
        $missing = array_diff_key($escapes, $w->escaped);
        if ($missing === []) {
            return;
        }
        $pending = $group;
        while ($missing !== [] && ($node = array_pop($pending)) !== null) {
            $id = spl_object_id($node);
            if ($node->kind === NodeType::Text && isset($missing[$id])) {
                $w->escaped[$id] = $node;
                unset($missing[$id]);
            }
            foreach ($node->slotLists() as $children) {
                array_push($pending, ...$children);
            }
        }
    }

    /**
     * Adds `escape` to the ascending offsets of its node in `escapes`.
     *
     * @param array<int, list<int>> $escapes
     * @param \MarkupCarve\Carve\Writer\Check\Escape $escape
     */
    private static function insert(array &$escapes, Escape $escape): void
    {
        $id = spl_object_id($escape->node);
        $list = $escapes[$id] ?? [];
        $list[] = $escape->at;
        sort($list);
        $escapes[$id] = $list;
    }
}
