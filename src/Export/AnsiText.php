<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Export;

use MarkupCarve\Carve\Writer\Width;

/**
 * The SGR sequences and the text helpers of the plain-text and ANSI exports.
 *
 * @internal
 */
final class AnsiText
{
    /**
     * @var string
     */
    public const RESET = "\e[0m";

    /**
     * @var string
     */
    public const BOLD = "\e[1m";

    /**
     * @var string
     */
    public const DIM = "\e[2m";

    /**
     * @var string
     */
    public const ITALIC = "\e[3m";

    /**
     * @var string
     */
    public const UNDERLINE = "\e[4m";

    /**
     * @var string
     */
    public const STRIKE = "\e[9m";

    /**
     * @var string
     */
    public const REVERSE = "\e[7m";

    /**
     * @var string
     */
    public const FG_RED = "\e[31m";

    /**
     * @var string
     */
    public const FG_GREEN = "\e[32m";

    /**
     * @var string
     */
    public const FG_YELLOW = "\e[33m";

    /**
     * @var string
     */
    public const FG_BLUE = "\e[34m";

    /**
     * @var string
     */
    public const FG_MAGENTA = "\e[35m";

    /**
     * @var string
     */
    public const FG_CYAN = "\e[36m";

    /**
     * @var string
     */
    public const FG_BRIGHT_BLACK = "\e[90m";

    /**
     * @var string
     */
    public const FG_BRIGHT_MAGENTA = "\e[95m";

    /**
     * @var string
     */
    public const FG_BRIGHT_YELLOW = "\e[93m";

    /**
     * @var string
     */
    public const FG_BRIGHT_WHITE = "\e[97m";

    /**
     * @var array<string>
     */
    public const HEADING_COLORS = ["\e[95m", "\e[96m", "\e[94m", "\e[92m", "\e[93m", "\e[97m"];

    /**
     * Stands for a non-breaking space until the end, so the trims leave it alone; then it is a space.
     *
     * @var string
     */
    public const NBSP_HOLD = "\0";

    /**
     * Marks an empty code line of the plain target until the end, so that neither the trims nor the join of blank lines
     * between blocks takes it. The exports drop U+007F from author text.
     *
     * @var string
     */
    public const BLANK_HOLD = "\x7f";

    /**
     * @var array<int|string, string>
     */
    public const SUPERSCRIPT = [
        '0' => '⁰',
        '1' => '¹',
        '2' => '²',
        '3' => '³',
        '4' => '⁴',
        '5' => '⁵',
        '6' => '⁶',
        '7' => '⁷',
        '8' => '⁸',
        '9' => '⁹',
        '+' => '⁺',
        '-' => '⁻',
        '=' => '⁼',
        '(' => '⁽',
        ')' => '⁾',
        'n' => 'ⁿ',
        'i' => 'ⁱ',
    ];

    /**
     * @var array<int|string, string>
     */
    public const SUBSCRIPT = [
        '0' => '₀',
        '1' => '₁',
        '2' => '₂',
        '3' => '₃',
        '4' => '₄',
        '5' => '₅',
        '6' => '₆',
        '7' => '₇',
        '8' => '₈',
        '9' => '₉',
        '+' => '₊',
        '-' => '₋',
        '=' => '₌',
        '(' => '₍',
        ')' => '₎',
        'a' => 'ₐ',
        'e' => 'ₑ',
        'o' => 'ₒ',
        'x' => 'ₓ',
    ];

    public static function stripAnsi(string $text): string
    {
        return (string)preg_replace('/\e\[[0-9;]*m/', '', $text);
    }

    /**
     * Trims spaces, tabs and line breaks, keeping a held non-breaking space.
     *
     * @param string $text
     *
     * @return string
     */
    public static function trim(string $text): string
    {
        return trim($text, " \t\n\r");
    }

    public static function trimEnd(string $text): string
    {
        return rtrim($text, " \t\n\r");
    }

    /**
     * Blocks on one line: their breaks fold into spaces.
     *
     * @param string $text
     *
     * @return string
     */
    public static function oneLine(string $text): string
    {
        return (string)preg_replace('/[ \t\r]*(?:\n[ \t\r]*)+/', ' ', self::trim(str_replace(self::BLANK_HOLD, '', $text)));
    }

    public static function prefixLines(string $content, string $prefix): string
    {
        $lines = explode("\n", $content);

        return implode("\n", array_map(
            static fn (string $line): string => $line === '' || $line === self::BLANK_HOLD ? $line : $prefix . $line,
            $lines,
        ));
    }

    /**
     * Columns `$text` takes in a terminal; bidirectional controls are dropped from the output, so they take none.
     *
     * @param string $text
     *
     * @return int
     */
    public static function displayWidth(string $text): int
    {
        return Width::of(ExportText::stripBidi($text));
    }

    /**
     * Maps each character that has a form in `$map`, leaving SGR sequences of styled children intact.
     *
     * @param string $text
     * @param array<int|string, string> $map
     *
     * @return string
     */
    public static function mapOutsideSgr(string $text, array $map): string
    {
        $parts = preg_split('/(\e\[[0-9;]*m)/', $text, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
        foreach ($parts as $at => $part) {
            if ($at % 2 === 0) {
                $parts[$at] = strtr($part, $map);
            }
        }

        return implode('', $parts);
    }

    public static function decodeHtml(string $text): string
    {
        return html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
}
