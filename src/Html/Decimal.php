<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html;

/**
 * A CSS number as JavaScript writes the shortest decimal of a double, without an exponent (C2-H-057).
 *
 * @internal
 */
final class Decimal
{
    public static function of(float $value): string
    {
        $raw = json_encode($value, JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
        $parts = preg_split('/[eE]/', $raw);
        if ($parts === false || count($parts) === 1) {
            return str_contains($raw, '.') ? rtrim(rtrim($raw, '0'), '.') : $raw;
        }
        [$mantissa, $exponent] = $parts;
        $negative = str_starts_with($mantissa, '-');
        $unsigned = $negative ? substr($mantissa, 1) : $mantissa;
        $dot = strpos($unsigned, '.');
        $place = ($dot === false ? strlen($unsigned) : $dot) + (int)$exponent;
        $digits = str_replace('.', '', $unsigned);
        if ($place <= 0) {
            $decimal = '0.' . str_repeat('0', -$place) . $digits;
        } elseif ($place >= strlen($digits)) {
            $decimal = $digits . str_repeat('0', $place - strlen($digits));
        } else {
            $decimal = substr($digits, 0, $place) . '.' . substr($digits, $place);
        }

        return ($negative ? '-' : '') . (str_contains($decimal, '.') ? rtrim(rtrim($decimal, '0'), '.') : $decimal);
    }
}
