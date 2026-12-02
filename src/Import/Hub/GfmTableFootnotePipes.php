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
        $table = false;
        foreach ($lines as $index => $line) {
            if (self::separator($lines[$index + 1] ?? '') && str_contains($line, '|')) {
                $table = true;
            } elseif ($table && !str_contains($line, '|')) {
                $table = false;
            }
            if ($table && !self::separator($line)) {
                $lines[$index] = self::cell($line, $input);
            }
        }

        return implode("\n", $lines);
    }

    private static function separator(string $line): bool
    {
        return str_contains($line, '|')
            && preg_match('/^\s*\|?\s*:?-+:?\s*(?:\|\s*:?-+:?\s*)*\|?\s*$/', $line) === 1;
    }

    private static function cell(string $line, string $input): string
    {
        return preg_replace_callback('/\[\^([^\]\r\n]*\\\\\|[^\]\r\n]*)\]/', static function (array $match) use ($input): string {
            $definition = '/^[ \t]*\[\^' . preg_quote($match[1], '/') . '\]:/m';
            if (preg_match($definition, $input) === 1) {
                return $match[0];
            }

            return '[^' . str_replace('\\|', '&#124;', $match[1]) . ']';
        }, $line) ?? $line;
    }
}
