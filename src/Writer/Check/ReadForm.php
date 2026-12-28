<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

/**
 * C2-B-067, C2-W-117: what the parse gives for a definition list that the writer lost in part or for a table with a comment
 * in front of its rows, so the texts in and behind it are still compared, and the nodes that a list loses for that.
 *
 * @internal
 */
final class ReadForm
{
    /**
     * @param list<\MarkupCarve\Carve\Writer\Check\Node>|null $blocks Null where they depend on more than the paragraphs of
     *   the list, or where a table stays whole.
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $lost
     * @param array<int, true> $standIns The nodes whose differences have a report elsewhere, by id.
     */
    public function __construct(
        public readonly ?array $blocks,
        public readonly array $lost,
        public readonly array $standIns,
    ) {
    }
}
