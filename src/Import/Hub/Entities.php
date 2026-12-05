<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use League\CommonMark\Util\Html5EntityDecoder;
use League\CommonMark\Util\RegexHelper;

/**
 * CommonMark's backslash escapes and character references, read in one pass. The library's `RegexHelper::unescape`
 * decodes references after removing escapes, so `\&lt;` became `<` (carve#7028).
 *
 * @internal
 */
final class Entities
{
    public static function decode(string $value): string
    {
        if (!str_contains($value, '&')) {
            return $value;
        }

        return preg_replace_callback(
            '/' . RegexHelper::PARTIAL_ENTITY . '/i',
            static fn (array $m): string => Html5EntityDecoder::decode($m[0]),
            $value,
        ) ?? $value;
    }

    /**
     * The value of a destination or title: escapes and references in one pass.
     */
    public static function unescape(string $value): string
    {
        return RegexHelper::unescape(self::escapesAsReferences($value));
    }

    /**
     * Each backslash escape as the numeric reference of its character, which the library's two passes then read once.
     */
    public static function escapesAsReferences(string $value): string
    {
        return preg_replace_callback(
            '/\\\\(' . RegexHelper::PARTIAL_ESCAPABLE . ')/',
            static fn (array $m): string => '&#' . ord($m[1]) . ';',
            $value,
        ) ?? $value;
    }
}
