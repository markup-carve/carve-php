<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension\View;

use MarkupCarve\Carve\Ast\Generated\ListNode;
use function count;

/**
 * The nested list of a table of contents: a deeper entry nests under the entry before it; a shallower one closes the
 * lists deeper than it.
 *
 * @internal
 */
final readonly class TocList
{
    private ViewEdit $edit;

    public function __construct()
    {
        $this->edit = new ViewEdit();
    }

    /**
     * @param list<\MarkupCarve\Carve\Extension\View\TocEntry> $entries
     * @param bool $ordered
     *
     * @return \MarkupCarve\Carve\Ast\Generated\ListNode|null
     */
    public function of(array $entries, bool $ordered): ?ListNode
    {
        if ($entries === []) {
            return null;
        }
        $root = new TocBranch();
        $levels = [$entries[0]->level];
        $branches = [$root];
        foreach ($entries as $entry) {
            $top = count($branches) - 1;
            if (!$branches[$top]->isEmpty() && $entry->level > $levels[$top]) {
                $branches[] = $branches[$top]->open();
                $levels[] = $entry->level;
                $top++;
            } elseif (!$branches[$top]->isEmpty()) {
                while ($top > 0 && $entry->level <= $levels[$top - 1]) {
                    array_pop($levels);
                    array_pop($branches);
                    $top--;
                }
                $levels[$top] = $entry->level;
            }
            $branches[$top]->add($this->edit->link('#' . $entry->id, $this->edit->copies($entry->text)));
        }

        return $root->node($ordered);
    }
}
