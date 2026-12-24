<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

/**
 * What an adapter does with the tree after its page pass.
 *
 * @internal
 */
final class PageBreakCleanup
{
    /**
     * @param bool $rawHtml
     * @param \MarkupCarve\Carve\Import\WordPaste|null $lists The Word pass that makes list items of paragraphs.
     * @param bool $clipboard Whether that pass runs.
     */
    public function __construct(
        public readonly bool $rawHtml,
        private readonly ?WordPaste $lists = null,
        private readonly bool $clipboard = false,
    ) {
    }

    /**
     * Whether a paragraph becomes a list item, where no snippet carrier is read.
     */
    public function takes(HtmlNode $node): bool
    {
        return $this->lists?->isItem($node) === true;
    }

    public function apply(HtmlNode $root): void
    {
        if ($this->clipboard) {
            $this->lists?->apply($root, $this->rawHtml);
        }
    }
}
