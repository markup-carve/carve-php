<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

/**
 * C2-M-122: the page breaks the `style` of an element gives, and the declarations it leaves.
 *
 * @internal
 */
final class PageBreakStyle
{
    /**
     * @param bool $before
     * @param bool $after
     * @param string $rest The value left for the `style`; empty when no declaration is left.
     */
    public function __construct(
        public readonly bool $before,
        public readonly bool $after,
        private readonly string $rest,
    ) {
    }

    /**
     * Takes the declarations of the sides that give a break out of the `style`.
     */
    public function takeOut(HtmlNode $node): void
    {
        if ($this->rest === '') {
            unset($node->attrs['style']);
        } else {
            $node->attrs['style'] = $this->rest;
        }
    }
}
