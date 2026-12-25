<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

/**
 * Where a bare URL of GFM 6.9 ends and which hosts it accepts, as cmark-gfm reads them.
 *
 * @internal
 */
final class GfmUrlBounds
{
    /**
     * The URL without its trailing punctuation, entity-like `&name;` and unbalanced `)`, taken off from the end.
     */
    public function trimTail(string $url): string
    {
        $at = strlen($url) - 1;
        $opens = substr_count($url, '(');
        $closes = substr_count($url, ')');
        while ($at >= 0) {
            $char = $url[$at];
            if ($char === ';') {
                $entityStart = $at - 1;
                while ($entityStart >= 0 && ctype_alpha($url[$entityStart])) {
                    $entityStart--;
                }
                if ($entityStart >= 0 && $entityStart < $at - 1 && $url[$entityStart] === '&') {
                    $at = $entityStart - 1;

                    continue;
                }
            }
            if ($char === ')' && $closes <= $opens) {
                break;
            }
            if (!str_contains('!"\')*,.:;?_~', $char)) {
                break;
            }
            if ($char === ')') {
                $closes--;
            }
            $at--;
        }

        return substr($url, 0, $at + 1);
    }

    /**
     * The host at the offset: up to whitespace or a mark other than `-`, `_` and `.`.
     */
    public function host(string $text, int $at): string
    {
        return preg_match('/\G(?:[^\s\p{P}\p{S}]|[-_.])*+/u', $text, $match, 0, $at) === 1 ? $match[0] : '';
    }

    /**
     * Whether the last two labels hold no `_`; a host of more than eleven labels is not checked.
     */
    public function validHost(string $host): bool
    {
        return substr_count($host, '.') > 10 || preg_match('/_[^.]*(?:\.[^.]*)?$/D', $host) !== 1;
    }
}
