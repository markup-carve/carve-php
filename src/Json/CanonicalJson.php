<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Json;

use stdClass;
use function count;
use function is_array;
use function is_float;
use function strlen;

/**
 * C2-A-217: one decoded tree value written as JCS bytes.
 *
 * @internal
 */
final class CanonicalJson
{
    /**
     * @var int Entries `$keyJson` holds before it is emptied; object keys a document writes itself can be many.
     */
    private const KEY_JSON_LIMIT = 4096;

    /**
     * @var array<string|int, string> The JSON of each object key written so far.
     */
    private array $keyJson = [];

    private string $out = '';

    public function of(mixed $value): string
    {
        $this->out = '';
        $this->write($value);

        return $this->out;
    }

    /**
     * C2-A-217: JCS orders object keys by UTF-16 code units and keeps array order. Written in one pass,
     * so no sorted copy of the tree is held beside it.
     */
    private function write(mixed $value): void
    {
        if ($value instanceof stdClass) {
            $value = get_object_vars($value);
        } elseif (!is_array($value)) {
            $this->out .= self::jsonScalar($value);

            return;
        } elseif (array_is_list($value)) {
            $this->out .= '[';
            $first = true;
            foreach ($value as $item) {
                if (!$first) {
                    $this->out .= ',';
                }
                $first = false;
                $this->write($item);
            }
            $this->out .= ']';

            return;
        }
        TreeEncoder::sortKeys($value);
        $this->out .= '{';
        $first = true;
        foreach ($value as $key => $item) {
            if (!$first) {
                $this->out .= ',';
            }
            $first = false;
            $this->out .= $this->keyJson[$key] ??= self::jsonScalar((string)$key);
            $this->out .= ':';
            $this->write($item);
        }
        $this->out .= '}';
        if (count($this->keyJson) > self::KEY_JSON_LIMIT) {
            $this->keyJson = [];
        }
    }

    /**
     * The JSON string and number spellings of RFC 8785.
     */
    private static function jsonScalar(mixed $value): string
    {
        if (is_float($value)) {
            return self::jsonNumber($value);
        }

        $json = json_encode(
            $value,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS | JSON_INVALID_UTF8_SUBSTITUTE,
        );

        return $json === false ? 'null' : $json;
    }

    private static function jsonNumber(float $value): string
    {
        if ($value === 0.0) {
            return '0';
        }
        // The precision -1 gives the shortest digits that read back, whatever the ini setting `serialize_precision` is.
        $text = sprintf('%.*h', -1, $value);
        if (!str_contains($text, 'e')) {
            return $text;
        }
        [$mantissa, $power] = explode('e', $text, 2);
        $exponent = (int)$power;
        if ($value < 0) {
            $sign = '-';
            $mantissa = substr($mantissa, 1);
        } else {
            $sign = '';
        }
        $mantissa = rtrim(rtrim($mantissa, '0'), '.');
        if (abs($value) < 1e-6 || abs($value) >= 1e21) {
            return $sign . $mantissa . 'e' . ($exponent >= 0 ? '+' : '') . $exponent;
        }
        $point = strpos($mantissa, '.');
        $before = $point === false ? strlen($mantissa) : $point;
        $digits = str_replace('.', '', $mantissa);
        $place = $before + $exponent;
        if ($place <= 0) {
            return $sign . '0.' . str_repeat('0', -$place) . $digits;
        }

        return $sign . ($place >= strlen($digits)
            ? $digits . str_repeat('0', $place - strlen($digits))
            : substr($digits, 0, $place) . '.' . substr($digits, $place));
    }
}
