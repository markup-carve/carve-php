<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html;

/**
 * Raw HTML while a diff moves, compares and marks rendered lines: one word without a tag, so its lines keep their column
 * and nothing in it is read as generated HTML. Rendered text holds no NUL, which is written as U+FFFD. The end is no NUL,
 * as two of these around a word would read as a place of `TypedCodeBlocks` or `DiffFragmentTargets`.
 *
 * @internal
 */
final readonly class OpaqueHtml
{
    /**
     * @param string $html
     * @param bool $moves Whether HTML of one line is left as it is, to move with the block around it.
     */
    public function hide(string $html, bool $moves = false): string
    {
        return $html === '' || ($moves && !str_contains($html, "\n")) ? $html : "\0\x02" . base64_encode($html) . "\x03";
    }

    public function show(string $html): string
    {
        $parts = preg_split('~\0\x02([A-Za-z0-9+/=]++)\x03~', $html, flags: PREG_SPLIT_DELIM_CAPTURE) ?: [$html];
        for ($at = 1, $count = count($parts); $at < $count; $at += 2) {
            $parts[$at] = base64_decode($parts[$at]);
        }

        return implode('', $parts);
    }
}
