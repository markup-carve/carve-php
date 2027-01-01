<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html;

use Closure;

/**
 * The place of the tag that ends the caption of a written table, behind each such tag in the raw HTML of the caption
 * (C2-H-221).
 *
 * @internal
 */
final class TableCaptionEnd
{
    /**
     * @var string
     */
    private const TAG = '</caption>';

    /**
     * @param string $html The table, its caption in front of its cells.
     * @param \Closure(): string $inlines The caption as the table holds it. A caption without a second tag never asks.
     */
    public static function find(string $html, Closure $inlines): int|false
    {
        $end = strpos($html, self::TAG);
        if ($end === false || strpos($html, self::TAG, $end + 1) === false) {
            return $end;
        }
        for ($own = substr_count($inlines(), self::TAG); $own > 0 && $end !== false; $own--) {
            $end = strpos($html, self::TAG, $end + 1);
        }

        return $end;
    }
}
