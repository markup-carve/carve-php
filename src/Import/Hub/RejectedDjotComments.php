<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

/**
 * Keep refused block-position Djot comments visible before the library scans list and quote ownership.
 *
 * @internal
 */
final class RejectedDjotComments
{
    public static function protect(string $source): string
    {
        if (!self::needsProtection($source)) {
            return $source;
        }
        $lines = explode("\n", $source);
        $out = [];
        $listOpen = false;
        $listBlank = false;
        $paragraphOpen = false;
        $quoteDepth = 0;
        $lazyQuoteEnded = false;
        $fence = null;
        $validComment = false;
        $itemEnd = null;
        for ($i = 0, $count = count($lines); $i < $count; $i++) {
            $line = $lines[$i];
            if ($i === $itemEnd) {
                $out[] = '';
                $listOpen = $paragraphOpen = false;
            }
            [$lineQuote] = self::quoteParts($line);
            $depth = substr_count($lineQuote, '>');
            $lazyQuoteExit = $quoteDepth > 0 && $depth === 0 && trim($line) !== '';
            if ($validComment) {
                $out[] = $line;
                $validComment = !str_contains($line, '%}');

                continue;
            }
            $early = self::earlyLine($line, $fence, $listOpen, $paragraphOpen);
            if ($early !== null) {
                [$written, $listOpen, $paragraphOpen] = $early;
                $out[] = $written;
                $quoteDepth = $depth;
                $lazyQuoteEnded = false;

                continue;
            }
            $listOpen = $listOpen && !($listBlank && self::leavesList($line));
            $listBlank = $listOpen && trim($line) === '';
            $opening = self::opening($line);
            $quotedParagraph = $opening !== null && self::quotedParagraphRefusal($lines, $i, $opening, $paragraphOpen);
            $closesQuote = self::closesDeeperQuote($depth, $quoteDepth, $paragraphOpen);
            $blockPosition = $opening !== null
                && (self::blockPosition($opening, $listOpen, $paragraphOpen || $closesQuote, $closesQuote) || $quotedParagraph);
            $refusal = $blockPosition ? self::refusal($lines, $i, $opening) : null;
            if (
                $refusal !== null
                && (self::endsQuote($lines, $i, $opening[1]) || self::quoteBoundary($lines, $refusal, $opening))
            ) {
                $blockPosition = false;
                $refusal = null;
            }
            $refused = $refusal !== null;
            if ($refused) {
                [$brace, $quote, $marker] = $opening;
                if (!$marker && $listOpen && $brace === strlen($quote)) {
                    $out[] = $quote === '' ? '' : rtrim($quote);
                    $listOpen = false;
                    $paragraphOpen = false;
                }
                if ($closesQuote || self::headingBefore($lines, $i, $quote, $paragraphOpen)) {
                    $out[] = $quote === '' ? '' : rtrim($quote);
                }
                if ($lazyQuoteEnded && $quote === '' && end($out) !== '') {
                    $out[] = '';
                }
                if ($quote !== '' && !$quotedParagraph && isset($lines[$refusal])) {
                    self::keepQuotePrefix($lines[$refusal], $quote);
                }
                self::keepInnerCommentOpeners($lines, $i, $quote, $quotedParagraph);
                $itemEnd = self::itemEnd($lines, $refusal, $quote === '' && ($listOpen || ($marker && !$paragraphOpen)));
                $line = substr_replace($line, '\\', $brace, 0);
            }
            $out[] = $line;
            [$listOpen, $paragraphOpen, $validComment] = self::advanceContext(
                $line,
                $listOpen,
                $paragraphOpen,
                $blockPosition,
                $refused,
                $lazyQuoteExit,
            );
            $quoteDepth = $depth;
            $lazyQuoteEnded = $lazyQuoteExit;
        }

        return implode("\n", $out);
    }

    private static function needsProtection(string $source): bool
    {
        if (!str_contains($source, '{%')) {
            return false;
        }

        return !self::onlySimpleComments($source);
    }

    private static function onlySimpleComments(string $source): bool
    {
        preg_match_all('/\{%/', $source, $matches, PREG_OFFSET_CAPTURE);
        foreach ($matches[0] as [, $at]) {
            if ($at > 0 && $source[$at - 1] !== "\n") {
                return false;
            }
            $break = strpos($source, "\n", $at);
            if ($break === false || str_contains(substr($source, $at, $break - $at), '}')) {
                return false;
            }
            $closer = strpos($source, '%}', $break + 1);
            if ($closer === false || preg_match('/\A[ \t]+[^\n{]*\z/', substr($source, $break + 1, $closer - $break - 1)) !== 1) {
                return false;
            }
        }

        return true;
    }

    private static function fenceLine(string $line, ?string &$fence): bool
    {
        if ($fence !== null) {
            $mark = preg_quote($fence[0], '/');
            if (preg_match('/\A[ \t]*' . $mark . '{' . strlen($fence) . ',}[ \t]*\r?\z/', $line) === 1) {
                $fence = null;
            }

            return true;
        }
        if (preg_match('/\A[ \t]*(`{3,}|~{3,}|%{3,})/', $line, $match) !== 1) {
            return false;
        }
        $fence = $match[1];

        return true;
    }

    /**
     * @return array{string, bool, bool}|null Written line and next list and paragraph state.
     */
    private static function earlyLine(string $line, ?string &$fence, bool $listOpen, bool $paragraphOpen): ?array
    {
        if (self::fenceLine($line, $fence)) {
            return [$line, false, false];
        }
        $single = self::singleLineRefusal($line);
        if ($single === null) {
            return null;
        }
        $line = substr_replace($line, '\\', $single, 0);
        [$listOpen, $paragraphOpen] = self::context($line, $listOpen, $paragraphOpen);

        return [$line, $listOpen, $paragraphOpen];
    }

    private static function singleLineRefusal(string $line): ?int
    {
        [$quote, $content] = self::quoteParts($line);
        if (
            preg_match('/\A[ \t]*(?:(?:[-*+]|[0-9]+[.)])[ \t]+)?\{%[^}\n]*%}[ \t]*\r?\z/', $content) !== 1
            || substr_count($content, '%') !== 3
        ) {
            return null;
        }

        return strlen($quote) + (int)strpos($content, '{%');
    }

    /**
     * Whether the line after `$at` is outside the quote, which no lazy line continues while the comment is open.
     *
     * @param array<string> $lines
     * @param int $at
     * @param string $quote
     */
    private static function endsQuote(array $lines, int $at, string $quote): bool
    {
        $next = $lines[$at + 1] ?? '';

        return trim($next) !== '' && substr_count(self::quoteParts($next)[0], '>') < substr_count($quote, '>');
    }

    /**
     * @param array<string> $lines
     * @param int $at
     * @param array{int, string, bool} $opening
     */
    private static function quoteBoundary(array &$lines, int $at, array $opening): bool
    {
        if (!isset($lines[$at]) || $opening[1] === '') {
            return false;
        }
        [$prefix, $content] = self::quoteParts($lines[$at]);
        $openDepth = substr_count($opening[1], '>');
        $depth = substr_count($prefix, '>');
        if (
            $opening[2] && $depth === $openDepth
            && preg_match('/\A(?:[-*+]|[0-9]+[.)])[ \t]+/', $content) === 1
        ) {
            return true;
        }
        if ($depth > 0 && $depth < $openDepth) {
            $lines[$at] = rtrim($prefix) . "\n" . $lines[$at];

            return true;
        }

        return false;
    }

    /**
     * @return array{int, string, bool}|null Opening brace offset, quote prefix, and whether this is a list marker line.
     */
    private static function opening(string $line): ?array
    {
        [$quote, $line] = self::quoteParts($line);
        if (preg_match('/\A[ \t]*(?:([-*+]|[0-9]+[.)])[ \t]+)?\{%/', $line, $match) !== 1) {
            return null;
        }
        $brace = strlen($quote) + strlen($match[0]) - 2;
        if (str_contains(substr($line, $brace - strlen($quote)), '}')) {
            return null;
        }

        return [$brace, $quote, ($match[1] ?? '') !== ''];
    }

    /**
     * @param array<string> $lines
     * @param int $start
     * @param array{int, string, bool} $opening
     */
    private static function refusal(array $lines, int $start, array $opening): ?int
    {
        [$brace, $quote] = $opening;
        $column = $brace - strlen($quote);
        for ($i = $start + 1, $count = count($lines); $i < $count; $i++) {
            [$prefix, $content] = self::quoteParts($lines[$i]);
            if (substr_count($prefix, '>') !== substr_count($quote, '>')) {
                return $i;
            }
            if (trim($content) === '' || strspn($content, " \t") <= $column) {
                return $i;
            }
            if (str_contains($content, '%}')) {
                return null;
            }
        }

        return count($lines);
    }

    /**
     * @param array<string> $lines
     * @param int $at
     * @param string $quote
     * @param bool $paragraphOpen
     */
    private static function headingBefore(array $lines, int $at, string $quote, bool $paragraphOpen): bool
    {
        if ($paragraphOpen || $at === 0) {
            return false;
        }
        [$prefix, $content] = self::quoteParts($lines[$at - 1]);

        return substr_count($prefix, '>') === substr_count($quote, '>')
            && preg_match('/\A#{1,6}[ \t]/', $content) === 1;
    }

    private static function leavesList(string $line): bool
    {
        return $line !== '' && $line[0] !== ' ' && $line[0] !== "\t" && !str_starts_with($line, '{%');
    }

    /**
     * As djot.js, no lazy line continues the open comment of an item, so a line left of the item follows the list.
     *
     * @param array<string> $lines
     * @param int $refusal
     * @param bool $inItem
     *
     * @return int|null The line that ends the item.
     */
    private static function itemEnd(array $lines, int $refusal, bool $inItem): ?int
    {
        return $inItem && preg_match('/\A(?:[ \t>]|\r?\z|(?:[-*+:]|\(?[0-9A-Za-z]+[.)])(?:[ \t]|\r?\z))/', $lines[$refusal] ?? '') !== 1
            ? $refusal : null;
    }

    private static function keepQuotePrefix(string &$line, string $openingQuote): void
    {
        [$prefix, $content] = self::quoteParts($line);
        $depth = substr_count($openingQuote, '>');
        if ($depth !== substr_count($prefix, '>') || trim($content) === '') {
            return;
        }
        $line = $prefix . str_repeat('\\> ', $depth) . $content;
    }

    /**
     * @param array<string> $lines
     * @param int $at
     * @param array{int, string, bool} $opening
     * @param bool $paragraphOpen
     */
    private static function quotedParagraphRefusal(array $lines, int $at, array $opening, bool $paragraphOpen): bool
    {
        if (!$paragraphOpen || $opening[1] === '' || $at === 0) {
            return false;
        }
        if ($at > 1 && preg_match('/\A[ \t]*(?:>[ \t]*)+\z/', $lines[$at - 2]) === 1) {
            return false;
        }
        [$previous] = self::quoteParts($lines[$at - 1]);

        return substr_count($previous, '>') === substr_count($opening[1], '>')
            && self::refusal($lines, $at, $opening) !== null
            && !self::inlineCloser($lines, $at, substr_count($opening[1], '>'));
    }

    /**
     * @param array<string> $lines
     * @param int $start
     * @param int $depth
     */
    private static function inlineCloser(array $lines, int $start, int $depth): bool
    {
        for ($i = $start + 1, $count = count($lines); $i < $count; $i++) {
            [$prefix, $content] = self::quoteParts($lines[$i]);
            if (substr_count($prefix, '>') !== $depth || trim($content) === '') {
                return false;
            }
            $nextOpen = strpos($content, '{%');
            $close = strpos($content, '%}');
            if ($close !== false && ($nextOpen === false || $close < $nextOpen)) {
                return true;
            }
            if ($nextOpen !== false) {
                return false;
            }
        }

        return false;
    }

    /**
     * @param array<string> $lines
     * @param bool $enabled
     * @param string $quote
     * @param int $start
     */
    private static function keepInnerCommentOpeners(array &$lines, int $start, string $quote, bool $enabled): void
    {
        if (!$enabled) {
            return;
        }
        $depth = substr_count($quote, '>');
        for ($i = $start + 1, $count = count($lines); $i < $count; $i++) {
            [$prefix, $content] = self::quoteParts($lines[$i]);
            if (substr_count($prefix, '>') !== $depth || trim($content) === '') {
                return;
            }
            $offset = strpos($content, '{%');
            if ($offset !== false) {
                $lines[$i] = substr_replace($lines[$i], '\\', strlen($prefix) + $offset, 0);
            }
        }
    }

    /**
     * @return array{bool, bool, bool} List, paragraph and valid-comment state.
     */
    private static function advanceContext(
        string $line,
        bool $listOpen,
        bool $paragraphOpen,
        bool $blockPosition,
        bool $refused,
        bool $lazyQuoteExit,
    ): array {
        if ($blockPosition && !$refused) {
            return [false, false, true];
        }
        [$listOpen, $paragraphOpen] = self::context($line, $listOpen, $paragraphOpen);

        return [$listOpen, $lazyQuoteExit ? false : $paragraphOpen, false];
    }

    /**
     * As djot.js, a `{` line under fewer quote marks than the open paragraph starts a block: it is no lazy line, and
     * the deeper quote ends before it.
     */
    private static function closesDeeperQuote(int $depth, int $quoteDepth, bool $paragraphOpen): bool
    {
        return $paragraphOpen && $depth > 0 && $depth < $quoteDepth;
    }

    /**
     * @return array{string, string}
     */
    private static function quoteParts(string $line): array
    {
        $prefix = '';
        while (preg_match('/\A[ \t]*>[ \t]?/', $line, $match) === 1) {
            $prefix .= $match[0];
            $line = substr($line, strlen($match[0]));
        }

        return [$prefix, $line];
    }

    /**
     * @param array{int, string, bool} $opening
     * @param bool $listOpen
     * @param bool $paragraphOpen
     * @param bool $closesQuote
     */
    private static function blockPosition(array $opening, bool $listOpen, bool $paragraphOpen, bool $closesQuote): bool
    {
        [$brace, $quote, $marker] = $opening;
        if ($marker || $closesQuote) {
            return true;
        }
        if ($listOpen) {
            return $brace === strlen($quote);
        }

        return !$paragraphOpen;
    }

    /**
     * @param string $line
     * @param bool $listOpen
     * @param bool $paragraphOpen
     *
     * @return array{bool, bool} Whether a list or ordinary paragraph is open after this line.
     */
    private static function context(string $line, bool $listOpen, bool $paragraphOpen): array
    {
        if (trim($line) === '') {
            return [$listOpen, false];
        }
        if (preg_match('/\A[ \t]*\{%.*%}[ \t]*\r?\z/', $line) === 1) {
            return [false, false];
        }
        if (preg_match('/\A(?:[-*+]|[0-9]+[.)])[ \t]+/', $line) === 1) {
            return $paragraphOpen ? [false, true] : [true, false];
        }
        [$quote, $content] = self::quoteParts($line);
        if ($quote !== '') {
            if (!$paragraphOpen && preg_match('/\A(?:[-*+]|[0-9]+[.)])[ \t]+/', $content) === 1) {
                return [true, false];
            }

            return [false, trim($content) !== '' && preg_match('/\A#{1,6}[ \t]/', $content) !== 1];
        }
        if ($listOpen) {
            return [$line[0] !== '#', false];
        }
        if (!$paragraphOpen && preg_match('/\A#{1,6}[ \t]/', $line) === 1) {
            return [false, false];
        }

        return [false, true];
    }
}
