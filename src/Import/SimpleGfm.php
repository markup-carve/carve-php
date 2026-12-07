<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

use MarkupCarve\Carve\Ast\AstVersion;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Confidence;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\Fidelity;
use MarkupCarve\Carve\Diagnostics\Severity;
use MarkupCarve\Carve\Generated\Option\ImportFormat;
use MarkupCarve\Carve\Import\Hub\InlineBudgetParser;
use MarkupCarve\Carve\Json\TreeReader;

/**
 * Internal engine type.
 *
 * @internal
 */
final class SimpleGfm
{
    /**
     * At 21 default GFM inline parsers, 256 bytes cannot exhaust the hub's 16,384 candidate positions.
     *
     * @var int
     */
    private const MAX_DIRECT_ROW_BYTES = 256;

    /**
     * @return \MarkupCarve\Carve\Import\ImportResult|null
     */
    public static function import(string $input): ?ImportResult
    {
        if (!str_starts_with($input, '|') || !str_ends_with($input, "\n") || str_contains($input, "\r")) {
            return null;
        }
        $lines = explode("\n", substr($input, 0, -1));
        if (in_array('', $lines, true)) {
            return null;
        }
        $diagnostics = [];
        $source = self::tableSource($lines, $diagnostics) ?? self::pipeParagraphSource($input, $lines, $diagnostics);
        if ($source === null) {
            return null;
        }
        $parsed = Carve::parse($source, positions: false);
        $decoded = json_decode(Carve::encodeTree($parsed), true, 4096, JSON_THROW_ON_ERROR);
        $document = [
            'type' => 'document',
            'astVersion' => AstVersion::CURRENT,
            'children' => is_array($decoded) ? ($decoded['children'] ?? []) : [],
        ];
        $json = json_encode($document, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return new ImportResult(TreeReader::document($json), $document, $diagnostics, $source);
    }

    /**
     * Try the direct reader only for the default GFM request.
     *
     * @internal
     */
    public static function importWhenDefault(string $input, bool $eligible): ?ImportResult
    {
        if (!$eligible) {
            return null;
        }
        HubImporter::requireLibrary(ImportFormat::Gfm);

        return self::import($input);
    }

    private static function assessment(string $type, int $line): Diagnostic
    {
        $code = 'markdown-' . match ($type) {
            'codeText' => 'code-text',
            default => $type,
        };

        return new Diagnostic(
            $code,
            Severity::Info,
            Channel::ImportAssessment,
            $type . ' assessed during GFM import',
            foreignType: $type,
            sourceLine: $line,
            fidelity: Fidelity::Preserved,
            confidence: Confidence::Exact,
        );
    }

    /**
     * @param string $input
     * @param int $line
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     * @param bool $pipes
     */
    private static function inlineSource(string $input, int $line, array &$diagnostics, bool $pipes): ?string
    {
        $output = '';
        for ($at = 0, $length = strlen($input); $at < $length;) {
            $char = $input[$at];
            if ($char === '*' || $char === '`') {
                $span = self::simpleSpan($input, $at, $pipes);
                if ($span === null) {
                    return null;
                }
                [$value, $at, $type] = $span;
                $output .= $value;
                $diagnostics[] = self::assessment($type, $line);

                continue;
            }
            if (!self::plain($char, $pipes)) {
                return null;
            }
            $output .= $char;
            $at++;
        }

        return $output;
    }

    /**
     * @return array{string, int, string}|null
     */
    private static function simpleSpan(string $input, int $at, bool $pipes): ?array
    {
        $char = $input[$at];
        $end = strpos($input, $char, $at + 1);
        if ($end === false || $end <= $at + 1) {
            return null;
        }
        $body = substr($input, $at + 1, $end - $at - 1);
        if (
            str_starts_with($body, ' ') || str_ends_with($body, ' ') || !self::plain($body, false)
            || !self::boundary($at === 0 ? null : $input[$at - 1], $pipes)
            || !self::boundary($input[$end + 1] ?? null, $pipes)
        ) {
            return null;
        }

        return [
            $char === '*' ? '/' . $body . '/' : substr($input, $at, $end - $at + 1),
            $end + 1, $char === '*' ? 'emphasis' : 'codeText',
        ];
    }

    private static function boundary(?string $char, bool $pipes): bool
    {
        return $char === null || $char === ' ' || ($pipes && $char === '|');
    }

    private static function plain(string $value, bool $pipes): bool
    {
        for ($at = 0, $length = strlen($value); $at < $length; $at++) {
            $code = ord($value[$at]);
            if (
                $code === 32 || ($code >= 48 && $code <= 57) || ($code >= 65 && $code <= 90)
                || ($code >= 97 && $code <= 122) || ($pipes && ($code === 124 || $code === 61))
            ) {
                continue;
            }

            return false;
        }

        return true;
    }

    /**
     * @return array<string>|null
     */
    private static function cells(string $line, ?int $columns = null): ?array
    {
        if (!str_starts_with($line, '|') || !str_ends_with($line, '|')) {
            return null;
        }
        $entries = array_map(trim(...), explode('|', substr($line, 1, -1)));

        return ($columns === null || count($entries) === $columns)
            && !in_array('', $entries, true) ? $entries : null;
    }

    /**
     * @param array<string> $lines
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     */
    private static function tableSource(array $lines, array &$diagnostics): ?string
    {
        if (count($lines) < 2) {
            return null;
        }
        $header = self::cells($lines[0]);
        $delimiter = $header === null ? null : self::cells($lines[1], count($header));
        if ($header === null || $delimiter === null) {
            return null;
        }
        foreach ($delimiter as $cell) {
            if (preg_match('/^-{3,}$/D', $cell) !== 1) {
                return null;
            }
        }
        $diagnostics[] = self::assessment('table', 1);
        $output = [];
        foreach ($lines as $at => $line) {
            if ($at === 1) {
                continue;
            }
            $row = self::tableRowSource($line, count($header), $at === 0, $at + 1, $diagnostics);
            if ($row === null) {
                return null;
            }
            $output[] = $row;
        }

        return implode("\n", $output) . "\n";
    }

    /**
     * @param string $line
     * @param int $columns
     * @param bool $header
     * @param int $sourceLine
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     */
    private static function tableRowSource(string $line, int $columns, bool $header, int $sourceLine, array &$diagnostics): ?string
    {
        if (strlen($line) > self::MAX_DIRECT_ROW_BYTES) {
            return null;
        }
        $row = self::cells($line, $columns);
        if ($row === null) {
            return null;
        }
        $converted = [];
        foreach ($row as $cell) {
            $value = self::inlineSource($cell, $sourceLine, $diagnostics, false);
            if ($value === null) {
                return null;
            }
            $converted[] = $value;
        }

        return '|' . ($header ? '= ' : ' ') . implode($header ? ' |= ' : ' | ', $converted) . ' |';
    }

    /**
     * @param string $input
     * @param array<string> $lines
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     */
    private static function pipeParagraphSource(string $input, array $lines, array &$diagnostics): ?string
    {
        // A pipe paragraph with too many inline markers must pass through the hub's candidate limit (C2-M-006).
        $marks = substr_count($input, '|') + substr_count($input, '*') + substr_count($input, '`')
            + substr_count($input, '=') + substr_count($input, "\n");
        if ($marks > InlineBudgetParser::MAX_CANDIDATES) {
            return null;
        }
        foreach ($lines as $line) {
            if (!str_starts_with($line, '|') || !str_ends_with($line, '|') || !self::safePipeMarks($line)) {
                return null;
            }
        }
        $diagnostics = [self::assessment('paragraph', 1)];
        $output = [];
        foreach ($lines as $at => $line) {
            $value = self::inlineSource($line, $at + 1, $diagnostics, true);
            if ($value === null) {
                return null;
            }
            $output[] = '\\' . $value;
        }

        return implode("\n", $output) . "\n";
    }

    private static function safePipeMarks(string $line): bool
    {
        for ($at = strpos($line, '='); $at !== false; $at = strpos($line, '=', $at + 1)) {
            if (($line[$at - 1] ?? null) !== '|' || ($line[$at + 1] ?? null) !== ' ') {
                return false;
            }
        }

        return true;
    }
}
