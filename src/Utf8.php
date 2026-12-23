<?php

declare(strict_types=1);

namespace MarkupCarve\Carve;

use function ord;
use function strlen;

/**
 * C2-B-218: UTF-8 decoding by maximal subparts while positions keep the original byte offsets.
 *
 * @internal
 */
final class Utf8
{
    /**
     * Preserve the common already-valid string without a PHP byte loop.
     */
    public static function repairIfNeeded(string $bytes): string
    {
        return !str_contains($bytes, "\0") && mb_check_encoding($bytes, 'UTF-8') ? $bytes : self::repair($bytes);
    }

    /**
     * @param string $bytes
     *
     * @return string
     */
    public static function repair(string $bytes): string
    {
        $out = '';
        $n = strlen($bytes);
        for ($i = 0; $i < $n;) {
            $b = ord($bytes[$i]);
            if ($b < 0x80) {
                $out .= $b === 0 ? "\u{FFFD}" : $bytes[$i];
                $i++;

                continue;
            }
            $length = self::length($b);
            $valid = $length > 1;
            $used = 1;
            while ($valid && $used < $length && $i + $used < $n) {
                $next = ord($bytes[$i + $used]);
                if ($next < 0x80 || $next > 0xBF || ($used === 1 && !self::second($b, $next))) {
                    $valid = false;

                    break;
                }
                $used++;
            }
            $valid = $valid && $used === $length;
            $out .= $valid ? substr($bytes, $i, $used) : "\u{FFFD}";
            $i += $used;
        }

        return $out;
    }

    /**
     * The byte length of the code point at `$at`, or of the ill-formed sequence that one U+FFFD replaces there.
     *
     * @param string $bytes
     * @param int $at
     *
     * @return int
     */
    public static function unitLength(string $bytes, int $at): int
    {
        $b = ord($bytes[$at]);
        if ($b < 0x80) {
            return 1;
        }
        $length = self::length($b);
        $n = strlen($bytes);
        $used = 1;
        while ($used < $length && $at + $used < $n) {
            $next = ord($bytes[$at + $used]);
            if ($next < 0x80 || $next > 0xBF || ($used === 1 && !self::second($b, $next))) {
                break;
            }
            $used++;
        }

        return $used;
    }

    private static function length(int $first): int
    {
        if ($first >= 0xC2 && $first <= 0xDF) {
            return 2;
        }
        if ($first >= 0xE0 && $first <= 0xEF) {
            return 3;
        }

        return $first >= 0xF0 && $first <= 0xF4 ? 4 : 1;
    }

    private static function second(int $first, int $second): bool
    {
        return !($first === 0xE0 && $second < 0xA0) && !($first === 0xED && $second > 0x9F)
            && !($first === 0xF0 && $second < 0x90) && !($first === 0xF4 && $second > 0x8F);
    }

    /**
     * C2-B-003, C2-B-004, C2-B-218: the column of `$to` where `$from` stands at `$column`: a tab moves to the next multiple
     * of 4, a code point or a replaced ill-formed sequence by one.
     */
    public static function columnBehind(string $s, int $from, int $to, int $column): int
    {
        for ($at = $from; $at < $to;) {
            $column = $s[$at] === "\t" ? $column + 4 - $column % 4 : $column + 1;
            $at += self::unitLength($s, $at);
        }

        return $column;
    }

    /**
     * `columnBehind()` for a whole well-formed string from column 0, without a step per character.
     */
    public static function columns(string $s): int
    {
        $column = 0;
        $length = strlen($s);
        for ($at = 0; $at < $length; $at++) {
            $run = strcspn($s, "\t", $at);
            $column += $run === 0 ? 0 : mb_strlen(substr($s, $at, $run), 'UTF-8');
            $at += $run;
            if ($at < $length) {
                $column += 4 - $column % 4;
            }
        }

        return $column;
    }
}
