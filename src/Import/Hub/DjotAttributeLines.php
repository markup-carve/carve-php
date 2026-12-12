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
     * @var string Tags a line djot.js reads as text, which the library's lazy-line tracker then reads as text too.
     */
    private const TEXT_TAG = "\0\x01";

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
     * when it has none. djot.js ends the region at an unindented line below an attribute line it reads as a block
     * (carve#7398); the library reads that line as lazy text.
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
        $base = strspn($lines[$start], " \t");
        $tags = [];
        $run = self::bareMarker($lines[$start]) || $this->fenceLine($lines[$start], true) ? $start + 1 : $start;
        $previous = null;
        for ($k = $start + 1; $k < $limit; $k++) {
            $line = $lines[$k];
            if (IndentationHelper::isBlankLine($line) || self::bareMarker($line)) {
                $run = $k + 1;
                $previous = IndentationHelper::isBlankLine($line) ? 'blank' : null;

                continue;
            }
            $indent = strspn($line, " \t");
            if ($indent <= $base) {
                $text = ltrim($line, " \t");
                // The library gives such a line to the term above it.
                if ($marker === null && str_starts_with($text, '{') && DjotAttributeOpener::closes([$text])) {
                    return [$k, $tags];
                }
                if ($this->lazyRefusedLine($lines, $run, $start, $k, $text, $previous)) {
                    $tags[$k] = self::TEXT_TAG;
                    $previous = self::TEXT_TAG;

                    continue;
                }
                if ($this->endsAt($text, $previous, $marker)) {
                    return $tags === [] ? null : [$k, $tags];
                }
                // A sibling item opens a paragraph of its own.
                if ($this->siblingMarker($marker, $text)) {
                    $run = $k;
                }
            }
            $previous = null;
            if ($indent > $base && preg_match(self::LINE, $line) === 1) {
                $previous = $this->readsAsText($lines, $k, $run, $start) ? self::TEXT_TAG : self::TAG;
                $tags[$k] = $previous;
            }
            $run = $this->fenceLine($line, $k === $run) ? $k + 1 : $run;
        }

        return $tags === [] ? null : [$limit, $tags];
    }

    /**
     * A refused group at the region's base column stays with the open paragraph as a lazy line.
     *
     * @param array<string> $lines
     * @param int $run
     * @param int $start
     * @param int $at
     * @param string $text
     * @param string|null $previous
     */
    private function lazyRefusedLine(
        array $lines,
        int $run,
        int $start,
        int $at,
        string $text,
        ?string $previous,
    ): bool {
        return str_starts_with($text, '{') && !str_starts_with(ltrim(substr($text, 1), " \t"), '%')
            && $previous !== 'blank' && $previous !== self::TAG && $run < $at
            && ($this->plainTermMarker($lines[$run]) || $this->paragraphMarker($lines, $run, $start) !== null)
            && !DjotAttributeOpener::closes([$text]);
    }

    private function plainTermMarker(string $line): bool
    {
        $text = ltrim($line, " \t");

        return str_starts_with($text, ': ') && ctype_alnum($text[2] ?? '');
    }

    /**
     * @param array{type: string, marker: string, content: string, start?: int, checked?: bool, taskMarker?: string,
     *     style?: string, marker_indent?: int, ambiguous?: bool, alpha_start?: int, alpha_style?: string,
     *     attrs?: string}|null $marker
     * @param string $text
     */
    private function siblingMarker(?array $marker, string $text): bool
    {
        return $marker === null ? str_starts_with($text, ':') : $this->listParser->parseListItemMarker($text) !== null;
    }

    /**
     * @param array<string> $lines
     * @param array<int, string> $tags
     *
     * @return array<string>
     */
    public function tag(array $lines, array $tags): array
    {
        foreach ($tags as $index => $tag) {
            if ($tag === self::TEXT_TAG && str_starts_with($lines[$index], '{') && $index > 0) {
                $above = $index - 1;
                while ($above > 0 && IndentationHelper::isBlankLine($lines[$above])) {
                    $above--;
                }
                $column = $this->afterMarkers($lines[$above])[2];
                $lines[$index] = str_repeat(' ', $column) . $lines[$index];
            }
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
            if (str_ends_with($line, self::TEXT_TAG)) {
                $lines[$index] = substr($line, 0, -2);
            } elseif (str_ends_with($line, self::TAG)) {
                $lines[$index] = substr($line, 0, -1);
            }
        }

        return $lines;
    }

    public static function untagText(string $text): string
    {
        return str_contains($text, self::TAG) ? (preg_replace('/\x00\x01?(?=\n|\z)/', '', $text) ?? $text) : $text;
    }

    /**
     * Whether an unindented line ends the region, as the library ends a list or a definition list there: a marker of
     * another list, a line after a blank line or a block attribute line, or a line that opens a block.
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

        return $previous === 'blank' || $previous === self::TAG || ($this->opensBlock)($text);
    }

    /**
     * Whether djot.js reads the attribute line `$at` as text: a group it refuses, or a line that continues every
     * container of the paragraph above it, so it is indented past the marker of the innermost one. `$run` is the
     * first line of the non-blank run the line ends.
     *
     * @param array<string> $lines
     * @param int $at
     * @param int $run
     * @param int $start
     */
    private function readsAsText(array $lines, int $at, int $run, int $start): bool
    {
        if (!DjotAttributeOpener::closes([ltrim($lines[$at], " \t")])) {
            return true;
        }
        if ($run >= $at) {
            return false;
        }
        $marker = $this->paragraphMarker($lines, $run, $start);

        return $marker !== null && strspn($lines[$at], " \t") > $marker;
    }

    /**
     * Whether the line opens a div or code fence, which holds no paragraph of its own, or closes one. A fence opens
     * only on the first line of a run; below paragraph text it is text.
     */
    private function fenceLine(string $line, bool $first): bool
    {
        $text = ltrim($line, " \t");
        if (preg_match('/^(?::{3,}|`{3,}|~{3,})[ \t]*$/', $text) === 1) {
            return true;
        }
        if (!$first) {
            return false;
        }
        [, $text] = $this->afterMarkers($line);

        return preg_match('/^(?::{3,}|`{3,}|~{3,})/', $text) === 1;
    }

    private static function bareMarker(string $line): bool
    {
        return preg_match('/^[ \t]*(?::|[-*+]|[0-9]+[.)])[ \t]*$/', $line) === 1;
    }

    /**
     * The column of the innermost container marker of the paragraph line `$first` opens, or null when it opens none.
     *
     * @param array<string> $lines
     * @param int $first
     * @param int $start
     */
    private function paragraphMarker(array $lines, int $first, int $start): ?int
    {
        [$marker, $text, $column] = $this->afterMarkers($lines[$first]);
        if ($text === '' || preg_match('/^[>{|#`~]/', $text) === 1 || ($this->opensBlock)($text)) {
            return null;
        }

        return $marker ?? $this->containerMarker($lines, $first, $start, $column);
    }

    /**
     * The column of the line's innermost list or description marker (null without one), the text after its markers,
     * and that text's column.
     *
     * @return array{int|null, string, int}
     */
    private function afterMarkers(string $line): array
    {
        $column = strspn($line, " \t");
        $text = ltrim($line, " \t");
        $marker = null;
        while (true) {
            $item = preg_match('/^:[ \t]+/', $text, $match) === 1 ? ['content' => substr($text, strlen($match[0]))]
                : $this->listParser->parseListItemMarker($text);
            $content = $item['content'] ?? '';
            if ($content === '') {
                break;
            }
            $marker = $column;
            $column += strlen($text) - strlen($content);
            $text = $content;
        }

        return [$marker, $text, $column];
    }

    /**
     * The marker column of the nearest line above `$first` that starts left of `$column`, the region's own marker
     * when there is none.
     *
     * @param array<string> $lines
     * @param int $first
     * @param int $start
     * @param int $column
     */
    private function containerMarker(array $lines, int $first, int $start, int $column): int
    {
        for ($k = $first - 1; $k > $start; $k--) {
            if (!IndentationHelper::isBlankLine($lines[$k]) && strspn($lines[$k], " \t") < $column) {
                return strspn($lines[$k], " \t");
            }
        }

        return strspn($lines[$start], " \t");
    }
}
