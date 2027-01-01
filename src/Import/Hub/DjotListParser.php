<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use Djot\Node\Block\ListBlock;
use Djot\Parser\Block\ListParser;

/**
 * The library list markers as djot.js 0.3.2 reads them: a marker ends at any white space, a task box is `[ ]`, `[x]` or
 * `[X]` one space after a bullet and before white space, and no attributes are glued to a marker (`-{.c}` is text).
 * A single roman letter keeps both styles open until a later item of the list narrows them, and is roman at the end.
 *
 * @internal
 */
final class DjotListParser extends ListParser
{
    /**
     * @var string A list marker before a tab, which the library reads only before a space.
     */
    private const MARKER_TAB = '/\A([-*+](?: \[[xX ]\])?|\d+[.)]|\(\d+\)|[a-zA-Z][.)]|\([a-zA-Z]\)'
        . '|[ivxlcdmIVXLCDM]+[.)]|\([ivxlcdmIVXLCDM]+\)|:)\t/';

    /**
     * @param string $line
     *
     * @return array{type: string, marker: string, content: string, start?: int, checked?: bool, taskMarker?: string,
     *     style?: string, marker_indent?: int, ambiguous?: bool, alpha_start?: int, alpha_style?: string,
     *     attrs?: string}|null
     */
    public function parseListItemMarker(string $line): ?array
    {
        // djot.js reads a roman marker in one case only: `Iv.` is text.
        if (
            preg_match('/\A\(?([ivxlcdmIVXLCDM]{2,})[.)]/', $line, $roman) === 1
            && strtolower($roman[1]) !== $roman[1] && strtoupper($roman[1]) !== $roman[1]
        ) {
            return null;
        }
        // Only a bare marker would not match with the tag; the content keeps it, as the library compares it with the source.
        $text = str_ends_with($line, "\0") && trim($line) === '+' ? '+' : $line;
        $info = parent::parseListItemMarker(preg_replace(self::MARKER_TAB, '$1 ', $text, 1) ?? $text);
        if ($info === null) {
            return null;
        }
        if ($info['type'] === ListBlock::TYPE_TASK && preg_match('/\A[-*+] \[[xX ]\](?:[ \t]|\z)/', $line) !== 1) {
            return [
                'type' => ListBlock::TYPE_BULLET,
                'marker' => $info['marker'],
                'content' => ltrim(substr($line, 1), " \t"),
            ];
        }

        return ($info['attrs'] ?? '') === '' ? $info : null;
    }
}
