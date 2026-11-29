<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

/**
 * Preserve authored abbr tags through the HTML hub. CommonMark treats them as raw HTML, although the HTML importer
 * can already read their semantic form. Definitions are recognized by GfmAbbreviationParser.
 */
final class GfmAbbreviations
{
    public static function tags(string $html): string
    {
        if (stripos($html, 'abbr') === false) {
            return $html;
        }

        return preg_replace_callback(
            '/<span data-carve-raw="html">([^<]*)<\/span>/',
            static function (array $match): string {
                $tag = html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
                $opening = preg_match('/\A<abbr\b(?:[^<>"\']|"[^"]*"|\'[^\']*\')*\/?>\z/i', $tag) === 1;
                $closing = preg_match('/\A<\/abbr\s*>\z/i', $tag) === 1;

                return $opening || $closing ? $tag : $match[0];
            },
            $html,
        ) ?? $html;
    }
}
