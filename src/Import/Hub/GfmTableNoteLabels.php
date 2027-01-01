<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

/**
 * The note definitions a table cell's escaped-pipe label can match: those outside code, raw HTML and table rows
 * (carve-js `gfmTableLabels`, carve#7386).
 *
 * @internal
 */
final class GfmTableNoteLabels
{
    /**
     * @var array<int, string>
     */
    private const HTML_BLOCK_TAGS = [
        'address', 'article', 'aside', 'blockquote', 'body', 'div', 'details', 'dl', 'fieldset', 'figcaption',
        'figure', 'footer', 'form', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'header',
        'hr', 'li', 'main', 'nav', 'ol',
        'p', 'section', 'table', 'ul',
    ];

    /**
     * The marker of a list item that a table row can stand behind.
     *
     * @var string
     */
    private const ITEM = '/^ {0,3}(?:[-+*]|[0-9]+[.)])[ \t]/';

    /**
     * @return array<string, string> First authored label by folded label.
     */
    public static function of(string $input): array
    {
        $lines = self::linesOf($input);
        $rows = [];
        foreach (self::tableRows($lines) as $row) {
            $rows[$row['start']] = true;
        }

        return self::definitions($lines, $rows);
    }

    /**
     * @return array<int, array{text: string, start: int, code: bool, raw: bool}>
     */
    private static function linesOf(string $input): array
    {
        $lines = [];
        $start = 0;
        foreach (explode("\n", $input) as $text) {
            $lines[] = ['text' => (string)preg_replace('/\r$/', '', $text), 'start' => $start, 'code' => false, 'raw' => false];
            $start += strlen($text) + 1;
        }
        if (!preg_match('/[<`~\t]/', $input) && !str_contains($input, '    ')) {
            return $lines;
        }
        $marker = '';
        $length = 0;
        $fenceDepth = 0;
        foreach ($lines as &$line) {
            // Unlike carve-js, a fence ends with its quote and an indented run opens none, as cmark-gfm reads them.
            $depth = self::quoteDepth($line['text']);
            if ($depth < $fenceDepth) {
                $marker = '';
            }
            $indented = preg_match('/^(?: {4}|\t)/', self::quoteContent($line['text'])) === 1;
            $text = self::tableLine($line['text']);
            $run = !$indented && preg_match('/^(`{3,}|~{3,})/', $text, $match) ? $match[1] : null;
            $line['code'] = $marker !== '' || $run !== null || $indented;
            if ($run === null) {
                continue;
            }
            if ($marker === '') {
                $marker = $run[0];
                $length = strlen($run);
                $fenceDepth = $depth;
            } elseif ($run[0] === $marker && strlen($run) >= $length && trim(substr($text, strlen($run))) === '') {
                $marker = '';
            }
        }
        unset($line);

        return self::markRawBlocks($lines);
    }

    /**
     * @return array{closing: string, untilBlank: bool}|null
     */
    private static function rawStart(string $text): ?array
    {
        if (preg_match('/^<(script|pre|style|textarea)\b/i', $text, $match)) {
            $end = '</' . strtolower($match[1]) . '>';

            return ['closing' => str_contains(strtolower($text), $end) ? '' : $end, 'untilBlank' => false];
        }
        if (str_starts_with($text, '<!--')) {
            return ['closing' => str_contains($text, '-->') ? '' : '-->', 'untilBlank' => false];
        }
        if (!preg_match('/^<\/?([a-z][a-z0-9-]*)\b/i', $text, $match)) {
            return null;
        }
        $complete = self::htmlEnd($text, 0);
        $block = in_array(strtolower($match[1]), self::HTML_BLOCK_TAGS, true)
            || $complete > 0 && trim(substr($text, $complete)) === '';

        return $block ? ['closing' => '', 'untilBlank' => true] : null;
    }

    /**
     * @param array<int, array{text: string, start: int, code: bool, raw: bool}> $lines
     *
     * @return array<int, array{text: string, start: int, code: bool, raw: bool}>
     */
    private static function markRawBlocks(array $lines): array
    {
        $closing = '';
        $untilBlank = false;
        foreach ($lines as &$line) {
            $text = self::tableLine($line['text']);
            if ($closing !== '') {
                $line['raw'] = true;
                if (str_contains(strtolower($text), $closing)) {
                    $closing = '';
                }

                continue;
            }
            if ($untilBlank) {
                if ($text === '') {
                    $untilBlank = false;
                } else {
                    $line['raw'] = true;
                }

                continue;
            }
            $start = $line['code'] ? null : self::rawStart($text);
            if ($start === null) {
                continue;
            }
            $line['raw'] = true;
            ['closing' => $closing, 'untilBlank' => $untilBlank] = $start;
        }
        unset($line);

        return $lines;
    }

    private static function htmlEnd(string $text, int $at): int
    {
        $quote = '';
        $length = strlen($text);
        for ($end = $at + 1; $end < $length; $end++) {
            $char = $text[$end];
            if ($quote !== '') {
                if ($char === $quote) {
                    $quote = '';
                }

                continue;
            }
            if ($char === '"' || $char === "'") {
                $quote = $char;

                continue;
            }
            if ($char === '>') {
                return $end + 1;
            }
        }

        return $at;
    }

    /**
     * @param array<int, array{text: string, start: int, code: bool, raw: bool}> $lines
     * @param array<int, true> $rows
     *
     * @return array<string, string>
     */
    private static function definitions(array $lines, array $rows): array
    {
        $labels = [];
        foreach ($lines as $line) {
            $content = self::tableLine($line['text']);
            if ($line['code'] || $line['raw'] || isset($rows[$line['start']]) || $content === '') {
                continue;
            }
            // A GFM note definition can interrupt a paragraph (carve#7386).
            if (preg_match('/^ {0,3}(?:(?:[-+*]|[0-9]{1,9}[.)])[ \t]+)*\[\^([^\]\n]+)\]:/u', $content, $match)) {
                $labels[GfmNotes::fold($match[1])] ??= $match[1];
            }
        }

        return $labels;
    }

    private static function tableLine(string $text): string
    {
        return trim((string)preg_replace('/^ {0,3}(?:>[ \t]*)*/', '', $text), " \t\n\r\0\x0B\f");
    }

    private static function quoteContent(string $text): string
    {
        return preg_match('/^ {0,3}(?:>[ \t]?)+/', $text, $match) ? substr($text, strlen($match[0])) : $text;
    }

    private static function quoteDepth(string $text): int
    {
        return substr_count(substr($text, 0, strlen($text) - strlen(self::quoteContent($text))), '>');
    }

    private static function delimiter(string $text): bool
    {
        if (!str_contains($text, '---') || !str_contains($text, '|')) {
            return false;
        }
        $line = self::tableLine($text);

        return str_contains($line, '|') && preg_match('/^\|?\s*:?-{3,}:?\s*(?:\|\s*:?-{3,}:?\s*)*\|?$/', $line) === 1;
    }

    private static function columns(string $text): int
    {
        $row = (string)preg_replace(['/^\|/', '/\|$/'], '', self::cellLine($text));
        $count = 1;
        $length = strlen($row);
        for ($at = 0; $at < $length; $at++) {
            if ($row[$at] === '|' && !self::isEscaped($row, $at)) {
                $count++;
            }
        }

        return $count;
    }

    private static function cellLine(string $text): string
    {
        return trim((string)preg_replace('/^(?:[-+*] |[0-9]+[.)] )/', '', self::tableLine($text)));
    }

    private static function sameTableContext(string $header, string $delimiterLine): bool
    {
        if (self::quoteDepth($header) !== self::quoteDepth($delimiterLine)) {
            return false;
        }
        if (!preg_match(self::ITEM, self::quoteContent($header), $item)) {
            return true;
        }
        $indent = strspn(self::quoteContent($delimiterLine), ' ');

        return $indent >= strlen($item[0]);
    }

    private static function startsBlock(string $text): bool
    {
        $content = ltrim(self::quoteContent($text));

        return preg_match('/^(?:[-+*][ \t]|[0-9]+[.)][ \t]|#{1,6}(?:[ \t]|$)|\[\^?[^\]\n]+\]:|`{3}|~{3}|:{3})/u', $content) === 1;
    }

    private static function isEscaped(string $text, int $at): bool
    {
        $slashes = 0;
        for ($previous = $at - 1; $previous >= 0 && $text[$previous] === '\\'; $previous--) {
            $slashes++;
        }

        return $slashes % 2 !== 0;
    }

    /**
     * @param array<int, array{text: string, start: int, code: bool, raw: bool}> $lines
     * @param int $at
     */
    private static function tableOpens(array $lines, int $at): bool
    {
        if ($at === 0) {
            return false;
        }
        $header = $lines[$at - 1];
        $separator = $lines[$at];
        if (preg_match('/^#{1,6}(?:[ \t]|$)/', ltrim(self::quoteContent($header['text'])))) {
            return false;
        }

        return !$header['code'] && !$header['raw'] && !$separator['code'] && !$separator['raw']
            && self::delimiter($separator['text']) && self::cellLine($header['text']) !== ''
            && self::columns($header['text']) === self::columns($separator['text'])
            && self::sameTableContext($header['text'], $separator['text']);
    }

    /**
     * @param array{text: string, start: int, code: bool, raw: bool} $header
     * @param array{text: string, start: int, code: bool, raw: bool} $line
     */
    private static function tableContinues(array $header, array $line): bool
    {
        return !$line['code'] && !$line['raw'] && str_contains(self::tableLine($line['text']), '|')
            && !self::startsBlock($line['text']) && self::sameTableContext($header['text'], $line['text']);
    }

    /**
     * @param array<int, array{text: string, start: int, code: bool, raw: bool}> $lines
     *
     * @return array<int, array{text: string, start: int, code: bool, raw: bool}>
     */
    private static function tableRows(array $lines): array
    {
        $rows = [];
        $count = count($lines);
        for ($at = 0; $at < $count; $at++) {
            if (!self::tableOpens($lines, $at)) {
                continue;
            }
            $header = $lines[$at - 1];
            array_push($rows, $header, $lines[$at]);
            for ($next = $at + 1; $next < $count && self::tableContinues($header, $lines[$next]); $next++) {
                $rows[] = $lines[$next];
            }
            // A table opened inside this one ends with it, unless this one stands in a list item and is indented.
            if (preg_match(self::ITEM, self::quoteContent($header['text'])) !== 1) {
                $at = $next - 1;
            }
        }

        return $rows;
    }
}
