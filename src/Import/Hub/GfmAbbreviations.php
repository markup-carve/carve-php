<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

/**
 * Preserve authored abbr tags through the HTML hub. CommonMark treats them as raw HTML, although the HTML importer
 * can already read their semantic form. Definitions are recognized by GfmAbbreviationParser.
 *
 * @internal
 */
final class GfmAbbreviations
{
    public static function hoistDefinitions(string $html): string
    {
        if (!str_contains($html, '<template data-carve-abbreviations>')) {
            return $html;
        }
        // A definition inside a quote or list item follows the top-level block that holds it, as in 0.1.
        $pattern = '/<\/?(?:blockquote|li|ul|ol)(?:\s[^>]*)?>'
            . '|<template data-carve-abbreviations>[\s\S]*?<\/template>/i';
        preg_match_all($pattern, $html, $matches, PREG_OFFSET_CAPTURE);
        $depth = 0;
        $at = 0;
        $body = '';
        $hoisted = [];
        $moved = false;
        foreach ($matches[0] as [$tag, $start]) {
            if (str_starts_with($tag, '<template')) {
                if ($depth > 0) {
                    $body .= substr($html, $at, $start - $at);
                    $hoisted[] = $tag;
                    $at = $start + strlen($tag);
                    $moved = true;
                }

                continue;
            }
            $depth += str_starts_with($tag, '</') ? -1 : 1;
            if ($depth === 0 && $hoisted !== []) {
                $end = $start + strlen($tag);
                $body .= substr($html, $at, $end - $at) . "\n" . implode("\n", $hoisted);
                $at = $end;
                $hoisted = [];
            }
        }
        if (!$moved) {
            return $html;
        }
        $rest = substr($html, $at);

        return $hoisted === [] ? $body . $rest : rtrim($body . $rest, "\r\n") . "\n" . implode("\n", $hoisted) . "\n";
    }

    public static function tags(string $html): string
    {
        if (stripos($html, 'abbr') === false) {
            return $html;
        }
        preg_match_all('/<span data-carve-raw="html">([^<]*)<\/span>/', $html, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        $paired = self::pairs($html, $matches);
        if ($paired === []) {
            return $html;
        }
        $out = '';
        $at = 0;
        foreach ($matches as $i => $match) {
            [$raw, $start] = $match[0];
            $out .= substr($html, $at, $start - $at) . ($paired[$i] ?? $raw);
            $at = $start + strlen($raw);
        }

        return $out . substr($html, $at);
    }

    /**
     * @param string $html
     * @param array<int, array<int, array{string, int}>> $matches
     *
     * @return array<int, string>
     */
    private static function pairs(string $html, array $matches): array
    {
        $open = [];
        $paired = [];
        $previous = 0;
        foreach ($matches as $i => $match) {
            [$raw, $start] = $match[0];
            if (preg_match('/<\/(?:p|li|blockquote|div|td|th|h[1-6])\b/i', substr($html, $previous, $start - $previous)) === 1) {
                $open = [];
            }
            $previous = $start + strlen($raw);
            $tag = html_entity_decode($match[1][0], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if (preg_match('/\A<abbr\b(?:[^<>"\']++|"[^"]*"|\'[^\']*\')*>\z/i', $tag) === 1) {
                $open[] = [$i, $tag];
            } elseif (preg_match('/\A<\/abbr\s*>\z/i', $tag) === 1 && $open !== []) {
                [$from, $opener] = array_pop($open);
                $paired[$from] = $opener;
                $paired[$i] = $tag;
            }
        }

        return $paired;
    }
}
