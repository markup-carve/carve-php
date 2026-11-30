<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use MarkupCarve\Carve\Diagnostics\Diagnostic;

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
     * One `import-attribute-dropped` entry per attribute block of a footnote definition, at the block's opening line.
     *
     * @param string $input The Djot source.
     * @param array<int> $definitionLines The one-based line of each footnote definition that carried attributes.
     *
     * @return array<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    public static function losses(string $input, array $definitionLines): array
    {
        sort($definitionLines);
        $lines = preg_split('/\r\n|\r|\n/', $input) ?: [];
        $lineStarts = [0];
        preg_match_all('/\r\n|\r|\n/', $input, $breaks, PREG_OFFSET_CAPTURE);
        foreach ($breaks[0] as [$break, $at]) {
            $lineStarts[] = $at + strlen($break);
        }
        $found = [];
        $floor = 0;
        foreach ($definitionLines as $definitionLine) {
            array_push($found, ...self::attributeLines($lines, $definitionLine, $floor));
            $floor = $definitionLine;
        }
        $out = [];
        foreach ($found as $sourceLine) {
            $text = $lines[$sourceLine - 1];
            $lead = strlen($text) - strlen(ltrim($text, " \t>"));
            $out[] = new Diagnostic(
                'import-attribute-dropped',
                'warning',
                'render-loss',
                self::MESSAGE,
                startOffset: $lineStarts[$sourceLine - 1] + $lead,
                endOffset: $lineStarts[$sourceLine - 1] + strlen($text),
                foreignType: 'footnote',
            );
        }

        return $out;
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
