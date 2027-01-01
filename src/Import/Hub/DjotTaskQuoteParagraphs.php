<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use Closure;
use Djot\Node\Block\BlockQuote;
use Djot\Node\Block\CodeBlock;
use Djot\Node\Block\ListBlock;
use Djot\Node\Block\ListItem;
use Djot\Node\Block\Paragraph;
use Djot\Node\Inline\SoftBreak;

/**
 * The text of a quote on the marker line of a task item stays one paragraph when its first line ends a fence that the
 * marker line opens.
 *
 * @internal
 */
final class DjotTaskQuoteParagraphs
{
    /**
     * @param \Djot\Node\Block\ListBlock $list
     * @param \Closure(\Djot\Node\Block\ListItem, \Djot\Node\Block\Paragraph): bool $endsFence Whether the paragraph starts on the line
     *     below the marker line of the item, which opens a quote.
     */
    public static function join(ListBlock $list, Closure $endsFence): void
    {
        foreach ($list->getChildren() as $item) {
            if (!$item instanceof ListItem || $item->getTaskMarker() === null) {
                continue;
            }
            foreach ($item->getChildren() as $block) {
                $first = $block->getChildren()[1] ?? null;
                if ($block instanceof BlockQuote && $first instanceof Paragraph && $endsFence($item, $first)) {
                    self::joinQuote($block);
                }
            }
        }
    }

    private static function joinQuote(BlockQuote $quote): void
    {
        $blocks = $quote->getChildren();
        $list = $blocks[0] ?? null;
        if (!$list instanceof ListBlock || !self::hasCodeBlock($list)) {
            return;
        }
        $count = count($blocks);
        for ($at = 1; $at + 1 < $count; $at++) {
            $left = $blocks[$at];
            $right = $blocks[$at + 1];
            if (!$left instanceof Paragraph || !$right instanceof Paragraph) {
                continue;
            }
            $left->appendChild(new SoftBreak());
            foreach ($right->getChildren() as $inline) {
                $right->removeChild($inline);
                $left->appendChild($inline);
            }
            $quote->removeChild($right);
            array_splice($blocks, $at + 1, 1);
            $count--;
            $at--;
        }
    }

    private static function hasCodeBlock(ListBlock $list): bool
    {
        foreach ($list->getChildren() as $item) {
            foreach ($item->getChildren() as $block) {
                if ($block instanceof CodeBlock) {
                    return true;
                }
            }
        }

        return false;
    }
}
