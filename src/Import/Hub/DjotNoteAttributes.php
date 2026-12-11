<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use MarkupCarve\Carve\Diagnostics\ByteRange;
use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Confidence;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\Fidelity;
use MarkupCarve\Carve\Diagnostics\RecordCode;
use MarkupCarve\Carve\Diagnostics\Severity;

/**
 * carve-js#5833 (carve-js `import/src/djot-note-attributes.ts`): the library drops the attributes of a footnote
 * definition, and a Carve footnote definition has no attributes either, so the import reports each such loss at its
 * Djot source line, as the 0.1 importer did with `djot-footnote-definition-attributes-dropped`.
 *
 * @internal
 */
final class DjotNoteAttributes
{
    /**
     * @var string
     */
    private const MESSAGE = 'Carve cannot represent attributes on a footnote definition; they were dropped.';

    /**
     * A block of Djot comments only sets no attribute, so nothing of it is lost (0.1). A comment may end at the brace.
     *
     * @var string
     */
    private const COMMENT_BLOCK = '/^\{(?:\s|%[^%]*%)*(?:%[^%}]*)?\}$/u';

    /**
     * An attribute line, blank lines, then a definition: the only shape the detached scan can report (carve-js).
     *
     * @var string
     */
    private const DETACHED = '/\}[ \t]*(?:\r?\n)(?:[ \t>]*\r?\n)+[ \t>]*\[\^[^\]\r\n]+\]:/u';

    /**
     * One `import-attribute-dropped` entry per dropped attribute block, at the block's opening line and column.
     *
     * @param string $input The Djot source.
     * @param array<array{starts: array<array{int, int}>|null, line: int}> $definitions Each footnote definition: the
     *   one-based line and byte column of each attribute block pending for it, or null for none, and its own line.
     * @param bool $kept Some note kept attributes, which carve-js reads from the Djot tree.
     *
     * @return array<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    public static function losses(string $input, array $definitions, bool $kept): array
    {
        if (!$kept && preg_match(self::DETACHED, $input) !== 1) {
            return [];
        }
        $lines = preg_split('/\r\n|\r|\n/', $input) ?: [];
        $lineStarts = [0];
        preg_match_all('/\r\n|\r|\n/', $input, $breaks, PREG_OFFSET_CAPTURE);
        foreach ($breaks[0] as [$break, $at]) {
            $lineStarts[] = $at + strlen($break);
        }
        $found = [];
        foreach ($definitions as $definition) {
            if ($definition['starts'] !== null) {
                array_push($found, ...$definition['starts']);
            } elseif ($definition['line'] > 0) {
                array_push($found, ...self::detachedStarts($lines, $definition['line']));
            }
        }
        usort($found, static fn (array $a, array $b): int => $a <=> $b);
        $out = [];
        foreach ($found as [$sourceLine, $column]) {
            $text = $lines[$sourceLine - 1] ?? '';
            $lineStart = $lineStarts[$sourceLine - 1];
            $out[] = new Diagnostic(
                new RecordCode(
                    'import-attribute-dropped',
                ),
                Severity::Warning,
                Channel::RenderLoss,
                self::MESSAGE,
                range: new ByteRange($lineStart + min($column, strlen($text)), $lineStart + strlen($text)),
                foreignType: 'footnote',
                sourceLine: $sourceLine,
                fidelity: Fidelity::Dropped,
                confidence: Confidence::Exact,
            );
        }

        return $out;
    }

    /**
     * Whether the `{...}` block holds only comments.
     */
    public static function commentOnly(string $block): bool
    {
        return preg_match(self::COMMENT_BLOCK, $block) === 1;
    }

    /**
     * The line index and byte column of each attribute block in one group of lines, comment-only blocks aside.
     *
     * @param array<string> $lines
     *
     * @return array<array{int, int}>
     */
    public static function groupBlocks(array $lines): array
    {
        $text = implode("\n", $lines);
        $length = strlen($text);
        $found = [];
        for ($at = 0; $at < $length;) {
            if ($text[$at] !== '{') {
                $at++;

                continue;
            }
            $close = self::blockEnd($text, $at);
            if ($close === null || $close === -1) {
                $at++;

                continue;
            }
            if (preg_match(self::COMMENT_BLOCK, substr($text, $at, $close - $at + 1)) !== 1) {
                $line = substr_count($text, "\n", 0, $at);
                $lineStart = $line === 0 ? 0 : (int)strrpos(substr($text, 0, $at), "\n") + 1;
                $found[] = [$line, $at - $lineStart];
            }
            $at = $close + 1;
        }

        return $found;
    }

    /**
     * Attribute lines a blank line detaches from the definition below, still reported by the 0.1 importer.
     *
     * @param array<string> $lines
     * @param int $definitionLine
     *
     * @return array<array{int, int}>
     */
    private static function detachedStarts(array $lines, int $definitionLine): array
    {
        $blank = $definitionLine - 1;
        while ($blank > 0 && self::content($lines[$blank - 1] ?? '') === '') {
            $blank--;
        }
        if ($blank === $definitionLine - 1) {
            return [];
        }

        return array_map(
            static fn (int $line): array => [$line, (int)strpos($lines[$line - 1], '{')],
            self::attributeLines($lines, $blank + 1, 0),
        );
    }

    /**
     * The text of a line once its block quote markers and spaces are gone.
     */
    private static function content(string $line): string
    {
        return rtrim(ltrim($line, " \t>"));
    }

    /**
     * The opening line of each attribute block right above the definition, top first; each is one loss, as in 0.1. The
     * scan reads the lines from the last blank one, never above `$floor`, so the runs of all definitions stay disjoint.
     *
     * @param array<string> $lines
     * @param int $definitionLine
     * @param int $floor
     *
     * @return array<int>
     */
    private static function attributeLines(array $lines, int $definitionLine, int $floor): array
    {
        $top = $definitionLine;
        while ($top - 1 > $floor && self::content($lines[$top - 2]) !== '') {
            $top--;
        }
        $run = array_map(self::content(...), array_slice($lines, $top - 1, $definitionLine - $top));
        $text = implode("\n", $run);
        $starts = [0];
        foreach ($run as $line) {
            $starts[] = $starts[count($starts) - 1] + strlen($line) + 1;
        }
        $found = [];
        $end = strlen($text) - 1;
        $line = count($run) - 1;
        $blocks = self::lineBlocks($text);
        for ($index = count($blocks) - 1; $index >= 0 && $blocks[$index][1] === $end; $index--) {
            [$open, , $comment] = $blocks[$index];
            while ($starts[$line] > $open) {
                $line--;
            }
            if (!$comment) {
                array_unshift($found, $top + $line);
            }
            $end = $open - 2;
        }

        return $found;
    }

    /**
     * The `{...}` blocks of `$text` that open a line, in order; a quoted value or a comment may hold braces or newlines.
     *
     * @return array<array{0: int, 1: int, 2: bool}> The opening and closing offset and whether only comments are inside.
     */
    private static function lineBlocks(string $text): array
    {
        $blocks = [];
        $length = strlen($text);
        for ($at = 0; $at < $length; $at++) {
            if ($text[$at] !== '{' || ($at > 0 && $text[$at - 1] !== "\n")) {
                continue;
            }
            $close = self::blockEnd($text, $at);
            // An unclosed block runs to the end, so no later block can close the run; stopping keeps the scan linear.
            if ($close === -1) {
                break;
            }
            if ($close === null) {
                continue;
            }
            $blocks[] = [$at, $close, preg_match(self::COMMENT_BLOCK, substr($text, $at, $close - $at + 1)) === 1];
            $at = $close;
        }

        return $blocks;
    }

    /**
     * The closing brace of the attribute block opening at `$open`; null at a nested brace, -1 past the text's end.
     */
    private static function blockEnd(string $text, int $open): ?int
    {
        $quoted = false;
        $comment = false;
        $length = strlen($text);
        for ($at = $open + 1; $at < $length; $at++) {
            $ch = $text[$at];
            if ($quoted) {
                if ($ch === '\\') {
                    $at++;
                } elseif ($ch === '"') {
                    $quoted = false;
                }
            } elseif ($comment) {
                $comment = $ch !== '%' && $ch !== '}';
            } elseif ($ch === '"') {
                $quoted = true;
            } elseif ($ch === '%') {
                $comment = true;
            } elseif ($ch === '{') {
                return null;
            }
            if ($ch === '}' && !$quoted) {
                return $at;
            }
        }

        return -1;
    }
}
