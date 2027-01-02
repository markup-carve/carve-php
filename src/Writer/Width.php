<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

/**
 * C2-W-119: the display width of a table segment, the sum of the widths of its grapheme clusters, 2 for a cluster with a
 * wide or fullwidth code point and 1 otherwise.
 *
 * @internal
 */
final class Width
{
    /**
     * @param string $text
     * @param \MarkupCarve\Carve\Writer\TextClusters $clusters Keeps the characters it has read, so one for many texts is faster.
     *
     * @return int
     */
    public static function of(string $text, TextClusters $clusters = new TextClusters()): int
    {
        if (preg_match('/[\r\x80-\xff]/', $text) !== 1) {
            return strlen($text);
        }

        return $clusters->width($text);
    }
}
