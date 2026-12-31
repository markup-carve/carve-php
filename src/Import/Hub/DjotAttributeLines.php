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
     * @var string The usual result of `blockMark()`.
     */
    private const BLOCK = "\t \t \t ";

    /**
     * @var string Behind a group that djot.js refuses, such as `{name}`. The library trims a NUL and takes the group.
     */
    private const REFUSED = "\0\x01";

    /**
     * The suffix that marks a line which opens the body of a definition: white space, so that the line reads as without
     * it, and no line ends with it. Of n + 1 different suffixes at most n end one of n lines.
     *
     * @param string $input
     * @param array<string> $lines
     */
    public static function blockMark(string $input, array $lines): string
    {
        if (!str_contains($input, self::BLOCK)) {
            return self::BLOCK;
        }
        $width = strlen(decbin(count($lines)));
        $ends = [];
        foreach ($lines as $line) {
            $ends[substr($line, -$width - 1)] = true;
        }
        $number = 0;
        do {
            $mark = strtr(sprintf('%0' . $width . 'b', $number++), '01', " \t") . "\t";
        } while (isset($ends[$mark]));

        return $mark;
    }

    /**
     * @param array<string> $lines
     *
     * @return array<string>
     */
    public static function tag(array $lines): array
    {
        foreach ($lines as $index => $line) {
            if (strpbrk($line, '}+') !== false && preg_match(self::LINE, $line) === 1) {
                $group = ltrim($line, " \t>");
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
