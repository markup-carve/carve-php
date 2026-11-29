<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use MarkupCarve\Carve\Import\HtmlNode;

/**
 * Restore the escaped pipes that league/commonmark's table splitter consumed before its bare URL parser ran.
 */
final class GfmTableUrlEscapes
{
    public static function restore(HtmlNode $root, string $source): void
    {
        if (!str_contains($source, '\\|')) {
            return;
        }
        if (preg_match_all('~(?:https?://|www\.)[^\s<>\[\]()]+~u', $source, $found) < 1) {
            return;
        }
        $urls = [];
        foreach ($found[0] as $candidate) {
            $token = self::token($candidate);
            $at = strpos($token, '\\|');
            if ($at === false) {
                continue;
            }
            $prefix = substr($token, 0, $at);
            $suffix = str_replace('\\|', '|', substr($token, $at));
            $urls[$prefix][$suffix] = str_replace('|', '%7C', $suffix);
        }
        if ($urls !== []) {
            self::walk($root, $urls, false);
        }
    }

    private static function token(string $candidate): string
    {
        $length = strlen($candidate);
        for ($i = 0; $i < $length; $i++) {
            if ($candidate[$i] === '\\' && ($candidate[$i + 1] ?? '') === '|') {
                $i++;

                continue;
            }
            if ($candidate[$i] === '|') {
                return substr($candidate, 0, $i);
            }
        }

        return rtrim($candidate, '?!.,:*_~');
    }

    /**
     * @param \MarkupCarve\Carve\Import\HtmlNode $parent
     * @param array<string, array<string, string>> $urls
     * @param bool $inCell
     */
    private static function walk(HtmlNode $parent, array $urls, bool $inCell): void
    {
        $inCell = $inCell || $parent->isElement('td') || $parent->isElement('th');
        foreach ($parent->children as $i => $child) {
            if ($inCell && $child->isElement('a') && isset($parent->children[$i + 1])) {
                self::join($child, $parent->children[$i + 1], $urls);
            }
            if ($child->isElement()) {
                self::walk($child, $urls, $inCell);
            }
        }
    }

    /**
     * @param \MarkupCarve\Carve\Import\HtmlNode $anchor
     * @param \MarkupCarve\Carve\Import\HtmlNode $next
     * @param array<string, array<string, string>> $urls
     */
    private static function join(HtmlNode $anchor, HtmlNode $next, array $urls): void
    {
        if (!$next->isText()) {
            return;
        }
        $prefix = $anchor->plain();
        $href = $anchor->attr('href');
        if ($href === null || ($href !== $prefix && $href !== 'http://' . $prefix)) {
            return;
        }
        $chosen = '';
        foreach ($urls[$prefix] ?? [] as $suffix => $_encoded) {
            if (strlen($suffix) > strlen($chosen) && str_starts_with($next->name, $suffix)) {
                $chosen = $suffix;
            }
        }
        if ($chosen !== '') {
            $anchor->attrs['href'] = $href . $urls[$prefix][$chosen];
            $anchor->append(new HtmlNode(HtmlNode::TEXT, $chosen));
            $next->name = substr($next->name, strlen($chosen));
        }
    }
}
