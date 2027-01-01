<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html;

/**
 * Raw HTML while a diff moves, compares and marks rendered lines: one word without a tag, so its lines keep their column
 * and nothing in it is read as generated HTML. Rendered text holds no NUL, which is written as U+FFFD.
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
        return $html === '' || ($moves && !str_contains($html, "\n")) ? $html : "\0" . base64_encode($html) . "\0";
    }

    public function show(string $html): string
    {
        $parts = explode("\0", $html);
        for ($at = 1, $count = count($parts); $at < $count; $at += 2) {
            $parts[$at] = base64_decode($parts[$at]);
        }

        return implode('', $parts);
    }
}
