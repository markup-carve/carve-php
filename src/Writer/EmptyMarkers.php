<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node\Document;

/**
 * The groups of a tree with a list marker that loses its text to the line ending, with a text at each such marker.
 *
 * @internal
 */
final readonly class EmptyMarkers
{
    /**
     * @param array<int, list<\MarkupCarve\Carve\Ast\Node>> $groups The blocks of each group, by the index of the first.
     * @param \MarkupCarve\Carve\Writer\MarkerContent $content
     */
    public function __construct(public array $groups, private MarkerContent $content)
    {
    }

    /**
     * The groups whose content reads back from their span but for the markers, with the tasks that became text.
     *
     * @param \MarkupCarve\Carve\Ast\Node\Document $read
     * @param array<int, array{int, int}> $spans
     *
     * @return array<int, list<int>>
     */
    public function held(Document $read, array $spans): array
    {
        $held = [];
        foreach ($this->content->blocksIn($read, array_intersect_key($spans, $this->groups)) as $first => $blocks) {
            $lost = $this->content->lostTasks($this->groups[$first], $blocks);
            if ($lost !== null) {
                $held[$first] = $lost;
            }
        }

        return $held;
    }
}
