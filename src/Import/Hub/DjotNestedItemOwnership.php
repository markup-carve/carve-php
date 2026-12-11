<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use Djot\Node\Block\CodeBlock;
use Djot\Node\Block\ListBlock;
use Djot\Node\Block\ListItem;
use Djot\Node\Block\Paragraph;
use Djot\Node\Block\RawBlock;
use Djot\Parser\Block\FencedBlockParser;
use Djot\Parser\Block\ListParser;
use Djot\Parser\Utility\IndentationHelper;

/**
 * Restore parent-column paragraphs that the Djot library keeps in a nested list after a closed fence.
 *
 * @internal
 */
final class DjotNestedItemOwnership
{
    /**
     * @param \Djot\Node\Block\ListBlock $list
     * @param array<string> $lines
     * @param int $start
     * @param int $consumed
     * @param \Djot\Parser\Block\ListParser $markers
     */
    public static function restore(ListBlock $list, array $lines, int $start, int $consumed, ListParser $markers): void
    {
        // Only a closed fence moves a paragraph, and every fence line holds three backticks or tildes.
        if (preg_grep('/`{3}|~{3}/', array_slice($lines, $start, $consumed)) === []) {
            return;
        }
        $base = strspn($lines[$start], " \t");
        $first = $markers->parseListItemMarker(ltrim($lines[$start], " \t"));
        if ($first === null) {
            return;
        }
        $starts = [$start];
        for ($i = $start + 1; $i < $start + $consumed; $i++) {
            if (strspn($lines[$i], " \t") !== $base) {
                continue;
            }
            $marker = $markers->parseListItemMarker(ltrim($lines[$i], " \t"));
            if ($marker !== null && $markers->itemMatchesList($first, $marker)) {
                $starts[] = $i;
            }
        }
        $items = $list->getChildren();
        if (count($starts) !== count($items)) {
            return;
        }
        foreach ($starts as $index => $itemStart) {
            $end = $starts[$index + 1] ?? $start + $consumed;
            $marker = $markers->parseListItemMarker(ltrim($lines[$itemStart], " \t"));
            $item = $items[$index];
            $candidates = $marker === null ? [] : self::parentColumnAfterFence($lines, $itemStart, $end, $marker, $markers);
            if (
                $marker !== null && $item instanceof ListItem
                && $candidates !== []
            ) {
                foreach ($candidates as $candidate) {
                    if (
                        self::moveParagraph($item, $candidate) && isset($starts[$index + 1])
                        && IndentationHelper::isBlankLine($lines[$end - 1])
                    ) {
                        $list->setTight(false);
                    }
                }
            }
        }
    }

    /**
     * @param array<string> $lines
     * @param int $start
     * @param int $end
     * @param array{content: string} $marker
     * @param \Djot\Parser\Block\ListParser $markers
     *
     * @return array<int>
     */
    private static function parentColumnAfterFence(array $lines, int $start, int $end, array $marker, ListParser $markers): array
    {
        $column = strspn($lines[$start], " \t")
            + strlen(ltrim($lines[$start], " \t")) - strlen($marker['content']);
        $fences = new FencedBlockParser();
        $open = null;
        $closed = false;
        $candidates = [];
        $innerIndex = 0;
        $seenInner = $markers->parseListItemMarker($marker['content']) !== null;
        for ($i = $start + 1; $i < $end; $i++) {
            $line = $lines[$i];
            $text = ltrim($line, " \t");
            if ($open !== null && $fences->isCodeFenceCloser($text, $open[0], strlen($open))) {
                $open = null;
                $closed = true;

                continue;
            }
            if ($open !== null) {
                continue;
            }
            $lineMarker = $markers->parseListItemMarker($text);
            if (strspn($line, " \t") === $column && $lineMarker !== null) {
                $innerIndex += $seenInner ? 1 : 0;
                $seenInner = true;
            }
            if ($closed && trim($line) !== '' && strspn($line, " \t") === $column) {
                if ($lineMarker === null) {
                    $candidates[$innerIndex] = $innerIndex;
                }
            }
            if (trim($line) === '') {
                continue;
            }
            $closed = false;
            $fenceText = $lineMarker['content'] ?? $text;
            $opener = $fences->parseCodeFenceOpener($fenceText);
            $open = $opener['fence'] ?? $fences->parseRawBlockOpener($fenceText)['fence'] ?? null;
        }

        return array_values($candidates);
    }

    private static function moveParagraph(ListItem $item, int $innerIndex): bool
    {
        $children = $item->getChildren();
        $inner = end($children);
        if (!$inner instanceof ListBlock) {
            return false;
        }
        $subitems = $inner->getChildren();
        if ($innerIndex !== array_key_last($subitems)) {
            return false;
        }
        $last = $subitems[$innerIndex] ?? null;
        if (!$last instanceof ListItem) {
            return false;
        }
        $blocks = $last->getChildren();
        $paragraph = array_pop($blocks);
        $before = end($blocks);
        if ($paragraph instanceof Paragraph && ($before instanceof CodeBlock || $before instanceof RawBlock)) {
            $last->removeChild($paragraph);
            $item->appendChild($paragraph);

            return true;
        }

        return false;
    }
}
