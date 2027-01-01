<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

/**
 * The spaces before a backlink of a note that other content follows (C2-M-063).
 *
 * @internal
 */
final class BacklinkSpaces
{
    public function trim(HtmlNode $item): void
    {
        $pending = [$item];
        while ($pending !== []) {
            $node = array_pop($pending);
            $before = null;
            // From the end, so a blank between two backlinks does not hide the text before the first.
            foreach (array_reverse($node->children) as $child) {
                if ($before !== null && $child->isText()) {
                    $child->name = rtrim($child->name, " \t");
                }
                if (InlineCarriers::isBacklink($child)) {
                    $before = $child;
                } elseif (!$child->isText() || $child->name !== '') {
                    $before = null;
                }
                $literal = $child->isElement('pre') || $child->isElement('code') || Elements::isRaw($child) || Elements::isRawSpan($child);
                if ($child->isElement() && !$literal && !Notes::isSection($child)) {
                    $pending[] = $child;
                }
            }
        }
    }
}
