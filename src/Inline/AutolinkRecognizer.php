<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Inline;

use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Utf8;
use function ord;
use function strlen;

/**
 * Recognizes URL and email forms inside an angle pair.
 *
 * @internal
 */
final class AutolinkRecognizer
{
    /**
     * @param string $b
     *
     * @return bool
     */
    public static function isUrl(string $b): bool
    {
        // C2-B-218: a NUL or a malformed byte reads as U+FFFD before the target is tested.
        if (str_contains($b, "\0") || !mb_check_encoding($b, 'UTF-8')) {
            $b = Utf8::repair($b);
        }
        $len = strlen($b);
        if ($len < 3 || strspn($b[0], Tables::AUTOLINK_SCHEME_FIRST) === 0) {
            return false;
        }
        $k = 1 + strspn($b, Tables::AUTOLINK_SCHEME_REST, 1);
        if ($k >= $len - 1 || $b[$k] !== ':') {
            return false;
        }
        $p = $k + 1;
        while ($p < $len) {
            $p += strspn($b, Tables::AUTOLINK_URL_CHARS, $p);
            if ($p >= $len) {
                return true;
            }
            if (ord($b[$p]) < 0x80) {
                return false;
            }
            $q = $p;
            while ($q < $len && ord($b[$q]) >= 0x80) {
                $q++;
            }
            $chunk = substr($b, $p, $q - $p);
            if (Chars::hasNonUrlUnicode($chunk)) {
                return false;
            }
            $p = $q;
        }

        return true;
    }

    /**
     * @param string $b
     *
     * @return bool
     */
    public static function isEmail(string $b): bool
    {
        $len = strlen($b);
        $at = strspn($b, Tables::AUTOLINK_EMAIL_CHARS);
        if ($at === 0 || $at >= $len || $b[$at] !== '@') {
            return false;
        }
        $dom = $at + 1;
        if (strspn($b, Tables::AUTOLINK_EMAIL_CHARS, $dom) !== $len - $dom) {
            return false;
        }
        $dot = strrpos($b, '.');
        if ($dot === false || $dot <= $dom || $dot === $len - 1) {
            return false;
        }

        return strspn($b, Tables::AUTOLINK_EMAIL_LAST, $dot + 1) === $len - $dot - 1;
    }
}
