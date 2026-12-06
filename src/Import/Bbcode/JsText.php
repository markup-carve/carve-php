<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Bbcode;

/**
 * The whitespace of the reference reader's `trim()` and `\s`, which include the Unicode spaces PHP's `trim()` leaves.
 *
 * @internal
 */
final class JsText
{
    /**
     * @var string
     */
    public const SPACE = '[\t\n\x0B\f\r \x{A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}\x{FEFF}]';

    public static function trim(string $value): string
    {
        return self::trimEnd(self::trimStart($value));
    }

    public static function trimStart(string $value): string
    {
        if ($value === '' || (ord($value[0]) < 0x80 && !ctype_space($value[0]))) {
            return $value;
        }

        return (string)preg_replace('/\A' . self::SPACE . '+/u', '', $value);
    }

    public static function trimEnd(string $value): string
    {
        if ($value === '' || (ord($value[-1]) < 0x80 && !ctype_space($value[-1]))) {
            return $value;
        }

        return (string)preg_replace('/' . self::SPACE . '+\z/u', '', $value);
    }
}
