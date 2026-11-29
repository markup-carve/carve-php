<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use League\CommonMark\Extension\CommonMark\Node\Block\HtmlBlock;
use League\CommonMark\Extension\Table\TableParser;
use League\CommonMark\Util\RegexHelper;

/**
 * Keep a GFM table's escaped pipe inside a bare URL until league/commonmark has parsed the cell's inlines.
 */
final class GfmTableUrlEscapes
{
    /**
     * @return array{string, string} The prepared source and its unique pipe marker, or an empty marker if unchanged.
     */
    public static function protect(string $source): array
    {
        if (!str_contains($source, '\\|') || !preg_match('~(?:https?://|www\.)~i', $source)) {
            return [$source, ''];
        }
        $marker = 'carveescapedpipe0';
        for ($n = 1; str_contains($source, $marker); $n++) {
            $marker = 'carveescapedpipe' . $n;
        }
        $scanEnd = self::scanEnd($source);
        $lines = preg_split('/(?<=\n)|(?<=\r)(?!\n)/', substr($source, 0, $scanEnd)) ?: [$source];
        $rows = self::tableRows($lines);
        foreach ($rows as $i) {
            $lines[$i] = self::protectRow($lines[$i], $marker);
        }
        $prepared = implode('', $lines) . substr($source, $scanEnd);

        return [$prepared, $prepared === $source ? '' : $marker];
    }

    private static function scanEnd(string $source): int
    {
        $lastEscape = strrpos($source, '\\|');
        if ($lastEscape === false) {
            return 0;
        }

        return self::nextLineStart($source, self::nextLineStart($source, $lastEscape));
    }

    private static function nextLineStart(string $source, int $at): int
    {
        $break = $at + strcspn($source, "\r\n", $at);
        if ($break === strlen($source)) {
            return $break;
        }

        return $break + ($source[$break] === "\r" && ($source[$break + 1] ?? '') === "\n" ? 2 : 1);
    }

    public static function restore(string $html, string $marker): string
    {
        if ($marker === '') {
            return $html;
        }
        $quoted = preg_quote($marker, '/');
        $html = preg_replace_callback(
            '/href="[^"]*' . $quoted . '[^"]*"/',
            static fn (array $match): string => self::restoreMarkers($match[0], $marker, true),
            $html,
        ) ?? $html;

        return self::restoreMarkers($html, $marker, false);
    }

    private static function restoreMarkers(string $text, string $marker, bool $href): string
    {
        return preg_replace_callback(
            '/' . preg_quote($marker, '/') . '(?:s([0-9]+)' . preg_quote($marker, '/') . ')?/',
            static function (array $match) use ($href): string {
                if (isset($match[1])) {
                    return str_repeat($href ? '%5C' : '\\', (int)$match[1]);
                }

                return $href ? '%7C' : '|';
            },
            $text,
        ) ?? $text;
    }

    /**
     * @param array<string> $lines
     *
     * @return array<int>
     */
    private static function tableRows(array $lines): array
    {
        $rows = [];
        $inTable = false;
        $tableQuoteDepth = 0;
        $fence = '';
        $fenceQuoteDepth = 0;
        $rawType = 0;
        $rawQuoteDepth = 0;
        $listIndent = 0;
        $previousEligible = false;
        $previousListIndent = 0;
        foreach ($lines as $i => $line) {
            $visible = self::visible($line);
            $quoteDepth = self::quoteDepth($line);
            $body = self::afterQuote($line);
            $indent = self::indentColumns($body);
            $startsList = preg_match('/^ *(?:[-+*] |[0-9]+[.)] )/', $body, $item) === 1;
            if ($startsList) {
                $listIndent = strlen($item[0]);
                $inTable = false;
            } elseif ($indent < $listIndent && trim($visible) !== '') {
                $listIndent = 0;
            }
            if ($indent - $listIndent >= 4) {
                $inTable = false;
                $previousEligible = false;

                continue;
            }
            if ($fence !== '' && $quoteDepth < $fenceQuoteDepth) {
                $fence = '';
            }
            if ($rawType !== 0 && $quoteDepth < $rawQuoteDepth) {
                $rawType = 0;
            }
            $wasFenced = $fence !== '';
            $wasRaw = $rawType !== 0;
            $hidden = $wasRaw && self::inRaw($visible, $rawType, $previousEligible || $inTable);
            if (!$hidden) {
                $hidden = self::inFence($visible, $fence)
                    || self::inRaw($visible, $rawType, $previousEligible || $inTable);
            }
            if ($hidden) {
                if (!$wasFenced && $fence !== '') {
                    $fenceQuoteDepth = $quoteDepth;
                }
                if (!$wasRaw && $rawType !== 0) {
                    $rawQuoteDepth = $quoteDepth;
                }
                $inTable = false;
                $previousEligible = false;

                continue;
            }
            if ($quoteDepth !== $tableQuoteDepth) {
                $inTable = false;
            }
            if (
                !$inTable && !$startsList && $previousEligible && $i > 0
                && $quoteDepth === self::quoteDepth($lines[$i - 1])
                && $indent >= $previousListIndent
                && self::isTableStart(self::visible($lines[$i - 1]), $visible)
            ) {
                $rows[] = $i - 1;
                $inTable = true;
                $tableQuoteDepth = $quoteDepth;
                $previousEligible = false;

                continue;
            }
            if ($inTable && trim($visible) !== '' && !self::startsBlock($visible)) {
                $rows[] = $i;
            } else {
                $inTable = false;
            }
            $previousEligible = trim($visible) !== '' && !self::startsBlock($visible);
            $previousListIndent = $listIndent;
        }

        return $rows;
    }

    private static function visible(string $line): string
    {
        return preg_replace('/^\s*(?:>\s*)*(?:[-+*] |[0-9]+[.)] )?/', '', $line) ?? $line;
    }

    private static function quoteDepth(string $line): int
    {
        preg_match('/^\s*((?:>\s*)*)/', $line, $match);

        return substr_count($match[1] ?? '', '>');
    }

    private static function afterQuote(string $line): string
    {
        return preg_replace('/^(?: {0,3}> ?)+/', '', $line) ?? $line;
    }

    private static function indentColumns(string $line): int
    {
        $columns = 0;
        for ($i = 0, $length = strlen($line); $i < $length; $i++) {
            if ($line[$i] === ' ') {
                $columns++;
            } elseif ($line[$i] === "\t") {
                $columns += 4 - $columns % 4;
            } else {
                break;
            }
        }

        return $columns;
    }

    private static function startsBlock(string $line): bool
    {
        $pattern = '/^(?:#{1,6}[ \t]|>|[-+*][ \t]|[0-9]{1,9}[.)][ \t]|`{3,}|~{3,}'
            . '|(?:\*\s*){3,}|(?:-\s*){3,}|(?:_\s*){3,})/';

        return preg_match($pattern, $line) === 1;
    }

    private static function inFence(string $line, string &$fence): bool
    {
        if (preg_match('/^(`{3,}|~{3,})/', $line, $match) !== 1) {
            return $fence !== '';
        }
        $run = $match[1];
        if ($fence === '') {
            $fence = $run;
        } elseif (
            $run[0] === $fence[0] && strlen($run) >= strlen($fence)
            && trim(substr($line, strlen($run))) === ''
        ) {
            $fence = '';
        }

        return true;
    }

    private static function inRaw(string $line, int &$type, bool $inParagraph): bool
    {
        if ($type !== 0) {
            if ($type >= HtmlBlock::TYPE_6_BLOCK_ELEMENT && trim($line) === '') {
                $type = 0;
            } elseif (
                $type >= HtmlBlock::TYPE_1_CODE_CONTAINER
                && $type <= HtmlBlock::TYPE_5_CDATA
                && preg_match(RegexHelper::getHtmlBlockCloseRegex($type), $line) === 1
            ) {
                $type = 0;
            }

            return true;
        }
        if (!str_starts_with($line, '<')) {
            return false;
        }
        for ($candidate = 1; $candidate <= 7; $candidate++) {
            if ($candidate === HtmlBlock::TYPE_7_MISC_ELEMENT && $inParagraph) {
                continue;
            }
            if (preg_match(RegexHelper::getHtmlBlockOpenRegex($candidate), $line) !== 1) {
                continue;
            }
            $type = $candidate;
            if (
                $type <= HtmlBlock::TYPE_5_CDATA
                && preg_match(RegexHelper::getHtmlBlockCloseRegex($type), $line) === 1
            ) {
                $type = 0;
            }

            return true;
        }

        return false;
    }

    private static function isTableStart(string $header, string $delimiter): bool
    {
        return str_contains($delimiter, '|')
            && preg_match('/^\|?\s*:?-+:?\s*(?:\|\s*:?-+:?\s*)*\|?\s*$/', $delimiter) === 1
            && count(TableParser::split($header)) === count(TableParser::split($delimiter));
    }

    private static function protectRow(string $line, string $marker): string
    {
        if (preg_match_all('~(?:https?://|www\.)[^\s<>]+~iu', $line, $found, PREG_OFFSET_CAPTURE) < 1) {
            return $line;
        }
        foreach (array_reverse($found[0]) as [$candidate, $at]) {
            $token = self::urlToken($candidate);
            $protected = self::protectToken($token, $marker);
            if (
                $protected === $token
                || self::insideMarkup(substr($line, 0, $at), substr($line, $at + strlen($token)))
            ) {
                continue;
            }
            $line = substr_replace($line, $protected, $at, strlen($token));
        }

        return $line;
    }

    private static function protectToken(string $token, string $marker): string
    {
        $out = '';
        $length = strlen($token);
        for ($i = 0; $i < $length; $i++) {
            if ($token[$i] === '\\') {
                $run = strspn($token, '\\', $i);
                if (($token[$i + $run] ?? '') === '|' && $run % 2 === 1) {
                    if ($run > 1) {
                        $out .= $marker . 's' . ($run - 1) . $marker;
                    }
                    $out .= $marker;
                    $i += $run;

                    continue;
                }
            }
            $out .= $token[$i];
        }

        return $out;
    }

    private static function insideMarkup(string $before, string $after): bool
    {
        $lastTagOpen = strrpos($before, '<');
        $lastTagClose = strrpos($before, '>');
        if ($lastTagOpen !== false && ($lastTagClose === false || $lastTagOpen > $lastTagClose)) {
            return true;
        }
        if (self::insideCodeSpan($before, $after)) {
            return true;
        }
        $lastOpen = strrpos($before, '[');
        $lastClose = strrpos($before, ']');
        if (
            $lastOpen !== false && ($lastClose === false || $lastOpen > $lastClose)
            && preg_match('/^\](?:\(|\[)/', $after) === 1
        ) {
            return true;
        }

        return preg_match('/\]\([^)]*$/', $before) === 1;
    }

    private static function insideCodeSpan(string $before, string $after): bool
    {
        $boundary = strlen($before);
        $runs = self::backtickRuns($before . $after);
        $next = [];
        $nextByLength = [];
        for ($i = count($runs) - 1; $i >= 0; $i--) {
            $length = $runs[$i][1];
            $next[$i] = $nextByLength[$length] ?? null;
            $nextByLength[$length] = $i;
        }
        for ($i = 0, $count = count($runs); $i < $count && $runs[$i][0] < $boundary; $i++) {
            $j = $next[$i];
            if ($j === null) {
                continue;
            }
            if ($runs[$j][0] >= $boundary) {
                return true;
            }
            $i = $j;
        }

        return false;
    }

    /**
     * @return array<array{int, int}>
     */
    private static function backtickRuns(string $line): array
    {
        preg_match_all('/`+/', $line, $found, PREG_OFFSET_CAPTURE);
        $runs = [];
        foreach ($found[0] as [$run, $at]) {
            $slashes = 0;
            for ($i = $at - 1; $i >= 0 && $line[$i] === '\\'; $i--) {
                $slashes++;
            }
            if ($slashes % 2 === 0) {
                $runs[] = [$at, strlen($run)];
            }
        }

        return $runs;
    }

    private static function urlToken(string $candidate): string
    {
        $depth = 0;
        $brackets = 0;
        $length = strlen($candidate);
        for ($i = 0; $i < $length; $i++) {
            $char = $candidate[$i];
            if ($char === '\\' && ($candidate[$i + 1] ?? '') === '|') {
                $i++;

                continue;
            }
            if ($char === '|') {
                break;
            }
            if ($char === '(') {
                $depth++;
            } elseif ($char === ')') {
                if ($depth === 0) {
                    break;
                }
                $depth--;
            } elseif ($char === '[') {
                $brackets++;
            } elseif ($char === ']') {
                if ($brackets === 0) {
                    break;
                }
                $brackets--;
            }
        }

        return rtrim(substr($candidate, 0, $i), '?!.,:*_~');
    }
}
