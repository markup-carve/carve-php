<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

/**
 * The library percent-encodes a destination. Carve holds what the author wrote (C2-A-112), so an import reads it again
 * from its source.
 *
 * @internal
 */
final class AuthoredDestinations
{
    /**
     * A destination as Carve spells it: a space or tab would end it, and 0.1 encoded the controls.
     */
    public static function spelled(string $source): string
    {
        $url = Entities::unescape($source);

        return preg_replace_callback(
            '/[\x00-\x20\x7f-\x{9f}]/u',
            static fn (array $m): string => rawurlencode($m[0]),
            $url,
        ) ?? $url;
    }

    /**
     * Whether the line at `$at` of `$source` continues a paragraph.
     */
    public static function continuesParagraphIn(string $source, int $at): bool
    {
        if ($at === 0) {
            return false;
        }
        // The previous line ends at `$at - 1`; search back from just before it without copying the prefix.
        $start = $at >= 2 ? strrpos($source, "\n", $at - 2 - strlen($source)) : false;
        $from = $start === false ? 0 : $start + 1;
        $previous = (string)preg_replace('/\A {0,3}(?:> ?)*/', '', substr($source, $from, max(0, $at - 1 - $from)));

        $block = '/\A {0,3}(?:\[[^\]]+\]:|#{1,6}(?:[ \t]|\z)|`{3,}|~{3,}|(?:[-*_][ \t]*){3,}\z|=+[ \t]*\z|[ \t])/';

        return trim($previous) !== '' && preg_match($block, $previous) !== 1;
    }

    private static function readAngle(string $source, int $at): ?string
    {
        $end = $at + 1;
        $length = strlen($source);
        while (($end += strcspn($source, "<>\n\\", $end)) < $length && $source[$end] === '\\') {
            $end += ctype_punct($source[$end + 1] ?? '') ? 2 : 1;
        }
        if (($source[$end] ?? '') !== '>') {
            return null;
        }

        return substr($source, $at + 1, $end - $at - 1);
    }

    public static function readDestination(string $source, int $at): ?string
    {
        $length = strlen($source);
        while ($at < $length && ($source[$at] === ' ' || $source[$at] === "\t" || $source[$at] === "\n")) {
            $at++;
        }
        if (($source[$at] ?? null) === '<') {
            return self::readAngle($source, $at);
        }
        $start = $at;
        $simple = strcspn($source, " \t\r\n)\\(", $at);
        if (!in_array($source[$at + $simple] ?? '', ['\\', '('], true)) {
            return $simple > 0 ? substr($source, $at, $simple) : null;
        }
        $parens = 0;
        while ($at < $length) {
            $char = $source[$at];
            // C2-I-010 reads only an escaped ASCII punctuation character as one.
            if ($char === '\\' && ctype_punct($source[$at + 1] ?? '')) {
                $at += 2;

                continue;
            }
            if ($char === '(') {
                $parens++;
            } elseif ($char === ')') {
                if ($parens === 0) {
                    break;
                }
                $parens--;
            } elseif ($char === "\n" || $char === "\r" || $char === "\t" || $char === ' ') {
                break;
            }
            $at++;
        }

        return $at > $start ? substr($source, $start, $at - $start) : null;
    }
}
