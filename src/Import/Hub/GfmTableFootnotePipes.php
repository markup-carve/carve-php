<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use Closure;

/**
 * Keep an escaped table pipe visible to inline footnote recognition. CommonMark's table parser strips the escape
 * before inline parsing; the decoded call resolves only to a definition carve-js `gfmTableLabels` also finds.
 *
 * @internal
 */
final class GfmTableFootnotePipes
{
    public static function protect(string $input, Sink $sink): string
    {
        if (!str_contains($input, '\\|') || !str_contains($input, '[^')) {
            return $input;
        }
        $lines = explode("\n", $input);
        [$definitions, $ignored, $nonParagraph] = self::sourceContext($lines);
        $shadows = str_contains($input, '    [^') || str_contains($input, "\t[^")
            ? new GfmTableShadows($input, $nonParagraph) : null;
        $spaceLabels = new GfmTableSpaceLabels($input, $ignored);
        $sink->spaceLabelRestore = $spaceLabels->outputKeys();
        $resolves = static function (string $label) use ($input, $sink): ?string {
            // A cell call whose decoded label names a definition resolves to it (carve#7386).
            $sink->gfmTableDefinitions ??= GfmTableNoteLabels::of($input);

            return $sink->gfmTableDefinitions[GfmNotes::fold(str_replace('\\|', '|', $label))] ?? null;
        };
        $table = false;
        foreach ($lines as $index => $line) {
            if (isset($ignored[$index])) {
                $table = false;

                continue;
            }
            $content = self::containerContent($line);
            $next = self::containerContent($lines[$index + 1] ?? '');
            if (self::separator($next) && str_contains($content, '|')) {
                $table = true;
            } elseif ($table && !str_contains($content, '|')) {
                $table = false;
            }
            if ($table && !self::separator($content)) {
                $lines[$index] = self::cell(
                    $line,
                    $definitions,
                    $resolves,
                    fn (string $label): ?string => $shadows?->keyFor($label),
                    $spaceLabels->keyFor(...),
                );
            }
        }

        if ($shadows !== null) {
            $shadows->replaceDefinitions($lines);
            $sink->tableShadowRestore = $shadows->restorations();
        }

        $spaceLabels->rewriteDefinitions($lines);

        return implode("\n", $lines);
    }

    private static function separator(string $line): bool
    {
        return str_contains($line, '|')
            && preg_match('/^\s*\|?\s*:?-+:?\s*(?:\|\s*:?-+:?\s*)*\|?\s*$/', $line) === 1;
    }

    private static function containerContent(string $line): string
    {
        $line = preg_replace('/^(?: {0,3}>[ \t]?)+/', '', $line) ?? $line;
        $line = ltrim($line, " \t");

        return preg_replace('/^(?:[-*+]|\d+[.)])[ \t]+(?=\|)/', '', $line) ?? $line;
    }

    /**
     * @param string $line
     * @param array<string, bool> $definitions
     * @param \Closure(string): ?string $resolves
     * @param \Closure(string): ?string $shadowKey
     * @param \Closure(string): ?string $spaceKey
     */
    private static function cell(string $line, array $definitions, Closure $resolves, Closure $shadowKey, Closure $spaceKey): string
    {
        // Consume complete code spans first; their bracket text must remain literal.
        $pattern = '/(?<!\\\\)(?:\\\\\\\\)*\K(?<!`)(`+)(?!`).*?\1(?!`)'
            . '|(?<!\\\\)\[\^([^\]\r\n]*\\\\\|[^\]\r\n]*)\](\([^()\r\n]*\)|\[[^\]\r\n]*\])?/';

        return preg_replace_callback($pattern, static function (array $match) use ($definitions, $resolves, $shadowKey, $spaceKey): string {
            $label = $match[2] ?? '';
            if (($match[3] ?? '') !== '') {
                return $match[0];
            }
            $resolved = $label === '' ? null : $resolves($label);
            $space = $label === '' ? null : $spaceKey($label);
            if ($space !== null && $resolved !== null) {
                return '[^' . $space . ']';
            }
            $shadow = $label === '' || ($resolved !== null && !str_contains($resolved, '\\|'))
                ? null : $shadowKey($label);
            if ($shadow !== null) {
                return '[^' . $shadow . ']';
            }
            if ($label === '' || isset($definitions[GfmNotes::fold($label)]) || $resolved !== null) {
                return $match[0];
            }

            // An entity keeps the call literal through CommonMark's footnote pass, even if an encoded label exists.
            return '&#91;^' . $label . ']';
        }, $line) ?? $line;
    }

    /**
     * @param list<string> $lines
     *
     * @return array{array<string, bool>, array<int, bool>, array<int, bool>}
     */
    private static function sourceContext(array $lines): array
    {
        $definitions = [];
        /** @var array<int, bool> $ignored */
        $ignored = [];
        /** @var array<int, bool> $nonParagraph */
        $nonParagraph = [];
        $fence = '';
        $fenceQuoteDepth = 0;
        $raw = '';
        foreach ($lines as $index => $line) {
            $quoteDepth = self::quoteDepth($line);
            if ($fence !== '' && $quoteDepth < $fenceQuoteDepth) {
                $fence = '';
                $fenceQuoteDepth = 0;
            }
            $content = self::containerContent($line);
            if ($raw !== '') {
                $ignored[$index] = true;
                $nonParagraph[$index] = true;
                if (($raw === 'blank' && trim($content) === '') || ($raw !== 'blank' && stripos($content, $raw) !== false)) {
                    $raw = '';
                }

                continue;
            }
            $dequoted = preg_replace('/^(?: {0,3}>[ \t]?)+/', '', $line) ?? $line;
            if (preg_match('/^( {4,}|\t)/', $dequoted) === 1) {
                $ignored[$index] = true;
                if ($fence !== '') {
                    $nonParagraph[$index] = true;
                }

                continue;
            }
            if (preg_match('/^(`{3,}|~{3,})/', $content, $match) === 1) {
                $ignored[$index] = true;
                $nonParagraph[$index] = true;
                if ($fence === '') {
                    $fence = $match[1];
                    $fenceQuoteDepth = $quoteDepth;
                } elseif ($match[1][0] === $fence[0] && strlen($match[1]) >= strlen($fence)) {
                    $fence = '';
                    $fenceQuoteDepth = 0;
                }

                continue;
            }
            if ($fence !== '') {
                $ignored[$index] = true;
                $nonParagraph[$index] = true;

                continue;
            }
            $raw = self::rawBlockEnd($content);
            if ($raw !== '') {
                $ignored[$index] = true;
                $nonParagraph[$index] = true;
                if ($raw !== 'blank' && stripos($content, $raw) !== false) {
                    $raw = '';
                }

                continue;
            }
            if (preg_match('/^\[\^([^\]]*\\\\\|[^\]]*)\]:/', $content, $match) === 1) {
                $definitions[GfmNotes::fold($match[1])] = true;
            }
        }

        return [$definitions, $ignored, $nonParagraph];
    }

    private static function quoteDepth(string $line): int
    {
        if (preg_match('/^(?: {0,3}>[ \t]?)+/', $line, $match) !== 1) {
            return 0;
        }

        return substr_count($match[0], '>');
    }

    private static function rawBlockEnd(string $content): string
    {
        if (str_starts_with($content, '<!--')) {
            return '-->';
        }
        if (preg_match('/^<(script|pre|style|textarea)(?:[ \t>])/i', $content, $match) === 1) {
            return '</' . strtolower($match[1]) . '>';
        }
        $blockTag = '/^<\/?(?:address|article|aside|blockquote|body|div|footer|form|h[1-6]'
            . '|head|header|html|main|nav|ol|section|table|ul)(?:[ \t>\/])/i';
        if (preg_match($blockTag, $content) === 1) {
            return 'blank';
        }

        return '';
    }
}
