<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

/**
 * The library gives a `{...}` line to the list item, term or description above it, and reads `: +` as one more
 * description; djot.js has none of these forms (carve#7397, carve-php#6496). Such a line gets a trailing NUL, which
 * the patterns of the library do not match and which it otherwise trims like white space. The input has no NUL of its
 * own at that point. Everything that keeps the text of a line takes the NUL off again.
 *
 * @internal
 */
final class DjotAttributeLines
{
    /**
     * @var string
     */
    private const LINE = '/\{[^{}]+\}[ \t]*\z|:[ \t]+\+[ \t]*\z/';

    /**
     * @var string Marks a tagged line that opens the body of a definition, as the group belongs to a block below it.
     */
    public const BLOCK = "\0";

    /**
     * @param array<string> $lines
     *
     * @return array<string>
     */
    public static function tag(array $lines): array
    {
        foreach ($lines as $index => $line) {
            if (strpbrk($line, '}+') !== false && preg_match(self::LINE, $line) === 1) {
                $lines[$index] = $line . "\0";
            }
        }

        return $lines;
    }

    /**
     * @param array<string> $lines
     *
     * @return array<int, true> The lines that open a group which no line closes before the next blank line.
     */
    public static function open(array $lines): array
    {
        $open = [];
        $closed = false;
        for ($at = count($lines) - 1; $at >= 0; $at--) {
            if (str_contains($lines[$at], '}')) {
                $closed = true;
            } elseif (trim($lines[$at]) === '') {
                $closed = false;
            } elseif (!$closed && str_starts_with(ltrim($lines[$at], " \t"), '{')) {
                $open[$at] = true;
            }
        }

        return $open;
    }

    public static function untag(string $text): string
    {
        return str_replace("\0", '', $text);
    }
}
