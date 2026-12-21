<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Lint;

/**
 * The ECMAScript patterns of the lint model as PCRE patterns, each translated once per process.
 *
 * @internal
 */
final class RegexDialect
{
    /**
     * D1: a memo of input-independent compiled data, on the lint static allowlist.
     */
    private static ?self $shared = null;

    /**
     * @var array<string, string> The PCRE pattern of each source and flags.
     */
    private array $patterns = [];

    /**
     * @var array<string, string> Byte-mode fallback for patterns that gained Unicode whitespace matching.
     */
    private array $bytePatterns = [];

    public static function pattern(string $source, string $flags = '', bool $emphasis = false): string
    {
        return (self::$shared ??= new self())->translate($source, $flags, $emphasis);
    }

    /**
     * The byte-mode fallback of a translated pattern, for a value that is not valid UTF-8.
     */
    public static function bytes(string $pattern): ?string
    {
        return self::$shared?->bytePatterns[$pattern] ?? null;
    }

    private function translate(string $source, string $flags, bool $emphasis): string
    {
        $key = (int)$emphasis . $flags . "\0" . $source;
        if (isset($this->patterns[$key])) {
            return $this->patterns[$key];
        }
        // ECMAScript \v denotes one vertical tab, while PCRE \v includes Unicode line separators.
        $source = str_replace(['\\u{', '\\v'], ['\\x{', '\\x0B'], $source);

        return $this->patterns[$key] = $this->compile($source, $flags, $emphasis);
    }

    private function compile(string $source, string $flags, bool $emphasis): string
    {
        // C2-B-165 and C2-W-139 exclude a retained BOM from emphasis neighbors. Tags use ECMAScript whitespace.
        $whitespace = '\\x{0009}-\\x{000D}\\x{0020}\\x{00A0}\\x{1680}\\x{2000}-\\x{200A}'
            . '\\x{2028}\\x{2029}\\x{202F}\\x{205F}\\x{3000}';
        if (!$emphasis) {
            $whitespace .= '\\x{FEFF}';
        }
        $originalUnicode = str_contains($flags, 'u') || str_contains($source, '\\p{') || str_contains($source, '\\x{');

        $escaped = '';
        $byteEscaped = '';
        $slashes = 0;
        $inClass = false;
        $translated = false;
        for ($i = 0, $length = strlen($source); $i < $length; $i++) {
            $char = $source[$i];
            $pair = substr($source, $i, 6);
            if ($char === '[' && ($pair === '[\\s\\S]' || $pair === '[\\S\\s]') && $slashes % 2 === 0) {
                // The complementary pair means any character, including the characters where PCRE and JS disagree.
                $escaped .= $pair;
                $byteEscaped .= $pair;
                $i += 5;
                $slashes = 0;

                continue;
            }
            if ($char === '\\' && $slashes % 2 === 0 && ($source[$i + 1] ?? '') === 's') {
                $escaped .= $inClass ? $whitespace : '[' . $whitespace . ']';
                $byteEscaped .= '\\s';
                $translated = true;
                $i++;
                $slashes = 0;

                continue;
            }
            if ($char === '\\' && $slashes % 2 === 0 && ($source[$i + 1] ?? '') === 'S' && !$inClass) {
                $escaped .= '[^' . $whitespace . ']';
                $byteEscaped .= '\\S';
                $translated = true;
                $i++;
                $slashes = 0;

                continue;
            }
            if ($slashes % 2 === 0 && ($char === '[' || $char === ']')) {
                $inClass = $char === '[';
            }
            if ($char === '~' && $slashes % 2 === 0) {
                $escaped .= '\\';
                $byteEscaped .= '\\';
            }
            $escaped .= $char;
            $byteEscaped .= $char;
            $slashes = $char === '\\' ? $slashes + 1 : 0;
        }

        if (!str_contains($flags, 'u') && ($originalUnicode || $translated)) {
            $flags .= 'u';
        }
        $pattern = '~' . $escaped . '~' . $flags;
        if ($translated && !$originalUnicode) {
            $this->bytePatterns[$pattern] = '~' . $byteEscaped . '~' . str_replace('u', '', $flags);
        }

        return $pattern;
    }
}
