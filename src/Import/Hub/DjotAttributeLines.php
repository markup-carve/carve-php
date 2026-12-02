<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use Closure;
use Djot\Parser\Utility\IndentationHelper;

/**
 * The library reads an indented `{...}` line below a list item's lines as the item's attributes, and the last line of
 * a description as the description's attributes; djot.js has neither form (carve#7397, carve-php#6496). Such a line
 * is read as djot.js reads it: text of a paragraph it continues, otherwise a block attribute group of its container.
 * The list and definition parsers get each such line with a trailing NUL, which the library's attribute patterns do
 * not match; a body parse and an inline parse remove it again.
 *
 * @internal
 */
final class DjotAttributeLines
{
    /**
     * @var string
     */
    public const TAG = "\0";

    /**
     * @var string An indented line of one attribute group, as the library reads an item or description attribute line.
     */
    private const LINE = '/^[ \t]+\{[^{}]+\}\s*$/';

    /**
     * @param \MarkupCarve\Carve\Import\Hub\DjotListParser $listParser
     * @param \Closure(string): bool $opensBlock
     */
    public function __construct(private DjotListParser $listParser, private Closure $opensBlock)
    {
    }

    /**
     * The end of the list or definition list region at `$start` and the tag of each of its attribute lines, or null
     * when it has none.
     *
     * @param array<string> $lines
     * @param int $start
     * @param int $limit
     * @param array<string, mixed>|null $marker The marker of the list, null for a definition list.
     *
     * @return array{int, array<int, string>}|null
     */
    public function region(array $lines, int $start, int $limit, ?array $marker): ?array
    {
        $base = IndentationHelper::getLeadingSpaces($lines[$start]);
        $tags = [];
        $previous = null;
        for ($k = $start + 1; $k < $limit; $k++) {
            $line = $lines[$k];
            if (IndentationHelper::isBlankLine($line)) {
                $previous = 'blank';

                continue;
            }
            $indent = IndentationHelper::getLeadingSpaces($line);
            if ($indent <= $base && $this->endsAt(ltrim($line, " \t"), $previous, $marker)) {
                return $tags === [] ? null : [$k, $tags];
            }
            $previous = null;
            if ($indent > $base && preg_match(self::LINE, $line) === 1) {
                $tags[$k] = self::TAG;
            }
        }

        return $tags === [] ? null : [$limit, $tags];
    }

    /**
     * @param array<string> $lines
     * @param array<int, string> $tags
     *
     * @return array<string>
     */
    public static function tag(array $lines, array $tags): array
    {
        foreach ($tags as $index => $tag) {
            $lines[$index] = rtrim($lines[$index], "\r\n") . $tag;
        }

        return $lines;
    }

    /**
     * @param array<string> $lines
     *
     * @return array<string>
     */
    public static function untag(array $lines): array
    {
        foreach ($lines as $index => $line) {
            if (str_ends_with($line, self::TAG)) {
                $lines[$index] = substr($line, 0, -1);
            }
        }

        return $lines;
    }

    public static function untagText(string $text): string
    {
        return str_contains($text, self::TAG) ? (preg_replace('/\x00(?=\n|\z)/', '', $text) ?? $text) : $text;
    }

    /**
     * Whether an unindented line ends the region, as the library ends a list or a definition list there: a marker of
     * another list, a line after a blank line, or a line that opens a block.
     *
     * @param string $text
     * @param string|null $previous
     * @param array<string, mixed>|null $marker
     */
    private function endsAt(string $text, ?string $previous, ?array $marker): bool
    {
        if ($marker === null) {
            if (str_starts_with($text, ':')) {
                return false;
            }
        } else {
            $item = $this->listParser->parseListItemMarker($text);
            if ($item !== null) {
                return !$this->listParser->itemMatchesList($marker, $item);
            }
        }

        return $previous === 'blank' || ($this->opensBlock)($text);
    }
}
