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
     * @var string The container markers in front of the text of a line.
     */
    public const MARKERS = '/\A(?:[ \t>]|(?:[-+*:]|\(?+(?:[0-9]+|[A-Za-z]+)[.)]|\[[ xX]\]|\[\^[^\]]+\]:)[ \t])++/';

    /**
     * @var string Behind a group that djot.js refuses, such as `{name}`. The library trims a NUL and takes the group.
     */
    private const REFUSED = "\0\x01";

    /**
     * @param array<int, string> $lines
     *
     * @return array<int, string>
     */
    public static function tag(array $lines): array
    {
        foreach ($lines as $index => $line) {
            if (strpbrk($line, '}+') !== false && preg_match(self::LINE, $line) === 1) {
                $group = preg_replace(self::MARKERS, '', $line) ?? $line;
                $refused = str_starts_with($group, '{') && !DjotAttributeOpener::closes([$group]);
                $lines[$index] = $line . ($refused ? self::REFUSED : "\0");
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
        return str_replace([self::REFUSED, "\0"], '', $text);
    }
}
