<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use Closure;
use Djot\Node\Block\ListBlock;
use Djot\Parser\Block\FencedBlockParser;
use Djot\Parser\Block\ListParser;
use Djot\Parser\Utility\IndentationHelper;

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
     * @param \Closure(string): bool $opensBlock Whether a line ends a list as a block of its own, by the block parser.
     */
    /**
     * @var bool Whether the open paragraph of the lookahead is a heading, which a block opener ends.
     */
    private bool $heading = false;

    private FencedBlockParser $fences;

    public function __construct(private Closure $opensBlock)
    {
        $this->fences = new DjotFencedBlockParser();
    }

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
        $info = parent::parseListItemMarker(preg_replace(self::MARKER_TAB, '$1 ', $line, 1) ?? $line);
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

    /**
     * @param array<string, mixed> $listInfo
     * @param array<string> $lines
     * @param int $start
     *
     * @return array<string, mixed>
     */
    public function disambiguateListStyle(array $listInfo, array $lines, int $start): array
    {
        $base = IndentationHelper::getLeadingSpaces($lines[$start]);
        $fence = null;
        $this->heading = false;
        $open = $this->opensParagraph($this->content($listInfo), false, $fence);
        $blank = false;
        $count = count($lines);
        for ($i = $start + 1; $i < $count; $i++) {
            $line = $lines[$i];
            if (IndentationHelper::isBlankLine($line)) {
                $blank = true;
                $open = false;

                continue;
            }
            if (IndentationHelper::getLeadingSpaces($line) > $base) {
                $open = $this->opensParagraph(ltrim($line, " \t"), $open, $fence);
                $blank = false;

                continue;
            }
            $item = $this->parseListItemMarker(ltrim($line, " \t"));
            if ($item === null) {
                // Only an open paragraph takes a lazy line.
                if ($blank || !$open || $fence !== null || ($this->opensBlock)($line)) {
                    break;
                }

                continue;
            }
            $blank = false;
            $fence = null;
            $alpha = self::narrows($listInfo, $item);
            if ($alpha === null) {
                $open = $this->opensParagraph($this->content($item), false, $fence);

                continue;
            }
            if ($alpha) {
                $listInfo['start'] = $listInfo['alpha_start'];
                $listInfo['style'] = $listInfo['alpha_style'];
            }

            break;
        }
        unset($listInfo['ambiguous'], $listInfo['alpha_start'], $listInfo['alpha_style']);

        return $listInfo;
    }

    /**
     * djot.js reads a thematic break before a list marker where a block opens, so `1. - ***` holds a break and no
     * sublist. Records the line with that content as a same-length run that the library reads as a break only.
     *
     * @param array<string> $lines
     * @param int $at
     * @param array{content: string} $item The item marker read from the line.
     * @param array<int, string> $breaks
     */
    public function collectBreakItem(array $lines, int $at, array $item, array &$breaks): void
    {
        $content = rtrim($item['content'], " \t");
        if (preg_match('/\A[-*][ \t]*[-*][ \t]*[-*][-* \t]*\z/', $content) !== 1) {
            return;
        }
        $char = substr_count($content, '*') >= substr_count($content, '-') ? '*' : '-';
        $line = rtrim($lines[$at], " \t\r\n");
        $breaks[$at] = substr($line, 0, strlen($line) - strlen($content)) . str_repeat($char, strlen($content));
    }

    /**
     * Whether a later item narrows an ambiguous list to alphabetic (true) or roman (false); null when both stay open.
     * An item of another type or delimiter ends the list, which is then roman.
     *
     * @param array<string, mixed> $listInfo
     * @param array<string, mixed> $item
     */
    private static function narrows(array $listInfo, array $item): ?bool
    {
        if ($item['type'] !== $listInfo['type'] || $item['marker'] !== $listInfo['marker']) {
            return false;
        }
        $roman = ($item['style'] ?? null) === $listInfo['style'];
        $alpha = ($item['alpha_style'] ?? $item['style'] ?? null) === $listInfo['alpha_style'];

        return $roman && $alpha ? null : $alpha;
    }

    /**
     * @param array<string, mixed> $info
     */
    private function content(array $info): string
    {
        return is_string($info['content'] ?? null) ? $info['content'] : '';
    }

    /**
     * Whether an item's line leaves a paragraph open for a lazy line: a heading and a quote do, a code fence and the
     * other blocks the library ends a list at do not.
     *
     * @param string $text The line without its indentation.
     * @param bool $open Whether a paragraph is open before it.
     * @param string|null $fence The open code fence.
     */
    private function opensParagraph(string $text, bool $open, ?string &$fence): bool
    {
        if ($fence !== null) {
            if (preg_match('/\A' . preg_quote($fence[0], '/') . '{' . strlen($fence) . ',}[ \t]*\z/', $text) === 1) {
                $fence = null;
            }

            return false;
        }
        if ($text === '' || ($open && !$this->heading)) {
            return $open;
        }
        if ($open && !($this->opensBlock)($text)) {
            return true;
        }
        $this->heading = false;
        $opener = $this->fences->parseCodeFenceOpener($text);
        if ($opener !== null) {
            $fence = $opener['fence'];

            return false;
        }
        if (preg_match('/\A#{1,6}(?:[ \t]|\z)/', $text) === 1) {
            return $this->heading = true;
        }
        if (preg_match('/\A>(?:[ \t]|\z)/', $text) === 1) {
            return true;
        }
        // A nested item leaves open what its own content opens.
        $item = $this->parseListItemMarker($text);
        if ($item !== null) {
            return $this->opensParagraph($this->content($item), false, $fence);
        }

        return !($this->opensBlock)($text);
    }
}
