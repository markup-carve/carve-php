<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html;

/**
 * Raw HTML of several lines while a diff moves and marks rendered lines: one word without a tag, so its lines keep their
 * column. Rendered text holds no NUL, which is written as U+FFFD. HTML of one line moves with the block around it.
 *
 * @internal
 */
final readonly class OpaqueHtml
{
    public function hide(string $html): string
    {
        return !str_contains($html, "\n") ? $html : "\0" . base64_encode($html) . "\0";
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
