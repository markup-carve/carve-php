<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

/**
 * C2-B-067, C2-W-117: what the parse gives for a definition list that the writer lost in part, so the texts in and behind
 * it are still compared, and the nodes that its source loses for that.
 *
 * @internal
 */
final class ReadForm
{
    /**
     * @param list<\MarkupCarve\Carve\Writer\Check\Node>|null $blocks Null where they depend on more than the paragraphs of
     *   the list.
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $lost
     * @param array<int, true> $standIns The nodes made for the form, by id.
     */
    public function __construct(
        public readonly ?array $blocks,
        public readonly array $lost,
        public readonly array $standIns,
    ) {
    }
}
