<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

/**
 * Keep an escaped table pipe visible to inline footnote recognition. CommonMark's table parser strips the escape
 * before inline parsing, which would let a different, unescaped definition resolve the call.
 */
final class GfmTableFootnotePipes
{
    public static function protect(string $input): string
    {
        if (!str_contains($input, '\\|') || !str_contains($input, '[^')) {
            return $input;
        }
        $lines = explode("\n", $input);
        $definitions = self::escapedDefinitions($lines);
        $table = false;
        foreach ($lines as $index => $line) {
            if (self::separator($lines[$index + 1] ?? '') && str_contains($line, '|')) {
                $table = true;
            } elseif ($table && !str_contains($line, '|')) {
                $table = false;
            }
            if ($table && !self::separator($line)) {
                $lines[$index] = self::cell($line, $definitions);
            }
        }

        return implode("\n", $lines);
    }

    private static function separator(string $line): bool
    {
        return str_contains($line, '|')
            && preg_match('/^\s*\|?\s*:?-+:?\s*(?:\|\s*:?-+:?\s*)*\|?\s*$/', $line) === 1;
    }

    /**
     * @param string $line
     * @param array<string, bool> $definitions
     */
    private static function cell(string $line, array $definitions): string
    {
        // Consume complete code spans first; their bracket text must remain literal.
        $pattern = '/(?<!`)(`+)(?!`).*?\1(?!`)|\[\^([^\]\r\n]*\\\\\|[^\]\r\n]*)\]/';

        return preg_replace_callback($pattern, static function (array $match) use ($definitions): string {
            if (($match[2] ?? '') === '' || isset($definitions[GfmNotes::fold($match[2])])) {
                return $match[0];
            }

            return '[^' . str_replace('\\|', '&#124;', $match[2]) . ']';
        }, $line) ?? $line;
    }

    /**
     * @param array<string> $lines
     *
     * @return array<string, bool>
     */
    private static function escapedDefinitions(array $lines): array
    {
        $definitions = [];
        $fence = '';
        foreach ($lines as $line) {
            if (preg_match('/^ {0,3}(`{3,}|~{3,})/', $line, $match) === 1) {
                if ($fence === '') {
                    $fence = $match[1];
                } elseif ($match[1][0] === $fence[0] && strlen($match[1]) >= strlen($fence)) {
                    $fence = '';
                }

                continue;
            }
            if ($fence === '' && preg_match('/^ {0,3}\[\^([^\]]*\\\\\|[^\]]*)\]:/', $line, $match) === 1) {
                $definitions[GfmNotes::fold($match[1])] = true;
            }
        }

        return $definitions;
    }
}
