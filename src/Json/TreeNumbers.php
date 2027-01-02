<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Json;

use function count;
use function is_string;
use function strlen;

/**
 * C2-A-219: every number of a tree JSON text is a finite binary64 value whose shortest spelling denotes the number the
 * text gives. One scan of the text over the tokens that can lose value; the path is walked only for a refusal.
 *
 * @internal
 */
final class TreeNumbers
{
    /**
     * A JSON string is skipped; a number matches when it has a fraction, an exponent or sixteen or more digits. Shorter
     * integers are binary64 values as they stand.
     *
     * @var string
     */
    private const CANDIDATE = '/"(?:[^"\\\\]++|\\\\.)*+"(*SKIP)(*FAIL)'
        . '|(?<![\d.eE+\-])-?(?:\d++(?:\.\d++(?:[eE][+-]?+\d++)?+|[eE][+-]?+\d++)|\d{16,}+)/';

    /**
     * Refuses the first number of `$json`, valid JSON text, that does not keep its value as binary64.
     *
     * @param string $json
     *
     * @throws \MarkupCarve\Carve\Json\CarveTreeError
     *
     * @return void
     */
    public static function check(string $json): void
    {
        $matches = [];
        if (preg_match_all(self::CANDIDATE, $json, $matches, PREG_OFFSET_CAPTURE) === false) {
            $matches = [self::scan($json)];
        }
        foreach ($matches[0] as [$token, $offset]) {
            if (!self::keeps($token)) {
                throw new CarveTreeError(self::pathOf($json, $offset), TreeErrorReason::JsonNumber, 'number');
            }
        }
    }

    /**
     * Whether a JSON number token reads as a finite binary64 value whose shortest spelling denotes the same number.
     */
    public static function keeps(string $token): bool
    {
        $value = (float)$token;
        if (!is_finite($value)) {
            return false;
        }

        return self::decimal($token) === self::decimal(self::spelled($value));
    }

    /**
     * `json_encode()` with each float in its shortest spelling, apart from the host's `serialize_precision`.
     */
    public function encode(mixed $value, int $flags = 0, int $depth = 512): string|false
    {
        $host = ini_get('serialize_precision');
        // An `ini_set()` that the host disabled does not exist. A precision below 17 then still rounds.
        if ($host === false || $host === '-1' || !function_exists('ini_set') || ini_set('serialize_precision', '-1') === false) {
            return $this->shortest(json_encode($value, $flags, max(1, $depth)));
        }
        try {
            return json_encode($value, $flags, max(1, $depth));
        } finally {
            ini_set('serialize_precision', $host);
        }
    }

    /**
     * `encode()` for a value that has to encode.
     *
     * @template T
     *
     * @param object|array<T>|string|float|int|bool|null $value
     * @param int $flags
     * @param int $depth
     *
     * @return string
     */
    public function text(object|array|string|float|int|bool|null $value, int $flags = 0, int $depth = 512): string
    {
        return (string)$this->encode($value, $flags | JSON_THROW_ON_ERROR, $depth);
    }

    /**
     * JSON text whose floats `check()` takes. Under a `serialize_precision` of 17 PHP writes more digits than read back.
     */
    private function shortest(string|false $json): string|false
    {
        if ($json === false || ini_get('serialize_precision') === '-1') {
            return $json;
        }

        return preg_replace_callback(self::CANDIDATE, $this->shortened(...), $json) ?? $json;
    }

    /**
     * The spelling `json_encode()` gives a refused float under a `serialize_precision` of -1. An integer stays: one that
     * is no binary64 value is refused, not rounded.
     *
     * @param array<string> $match
     */
    private function shortened(array $match): string
    {
        [$token] = $match;

        return strpbrk($token, '.eE') === false || self::keeps($token) ? $token : sprintf('%.*h', -1, (float)$token);
    }

    /**
     * The shortest digits that read back as `$value`, the nearest of that length (as RFC 8785 picks them), apart from
     * `serialize_precision`.
     */
    private static function spelled(float $value): string
    {
        for ($digits = 0; $digits < 17; $digits++) {
            $text = sprintf('%.' . $digits . 'e', $value);
            if ((float)$text === $value) {
                return $text;
            }
        }

        return sprintf('%.16e', $value);
    }

    /**
     * A number spelling as `digits e exponent` with no leading or trailing zeros; zero has no sign.
     */
    private static function decimal(string $number): string
    {
        if (preg_match('/^(-?)(\d+)(?:\.(\d+))?(?:[eE]([+-]?\d+))?$/', $number, $m) !== 1) {
            return 'x' . $number;
        }
        $fraction = $m[3] ?? '';
        $digits = ltrim($m[2] . $fraction, '0');
        if ($digits === '') {
            return '0';
        }
        $trimmed = rtrim($digits, '0');
        $exponent = (int)($m[4] ?? '0') - strlen($fraction) + strlen($digits) - strlen($trimmed);

        return $m[1] . $trimmed . 'e' . $exponent;
    }

    /**
     * The candidate tokens of `check()` without PCRE, for a text the pattern could not run on.
     *
     * @return array<int, array{0: string, 1: int}>
     */
    private static function scan(string $json): array
    {
        $out = [];
        $length = strlen($json);
        $i = strcspn($json, '"-0123456789');
        while ($i < $length) {
            if ($json[$i] === '"') {
                $i++;
                while ($i < $length) {
                    $i += strcspn($json, '"\\', $i);
                    if ($i >= $length || $json[$i] === '"') {
                        break;
                    }
                    $i += 2;
                }
                $i++;
            } else {
                $size = strspn($json, '-0123456789.eE+', $i);
                $token = substr($json, $i, $size);
                if (strcspn($token, '.eE') < $size || strlen(ltrim($token, '-')) >= 16) {
                    $out[] = [$token, $i];
                }
                $i += $size;
            }
            $i += strcspn($json, '"-0123456789', $i);
        }

        return $out;
    }

    /**
     * The JSON pointer of the token at `$offset`, walked from the tokens before it, so a key that occurs twice keeps
     * the path of the occurrence that holds the number.
     */
    private static function pathOf(string $json, int $offset): string
    {
        /** @var array<int, array{0: bool, 1: string|int, 2: bool}> $stack Object or not, key or index, expecting a key. */
        $stack = [];
        $i = 0;
        while ($i < $offset) {
            $char = $json[$i];
            $top = count($stack) - 1;
            if ($char === '"') {
                $end = $i + 1;
                while ($end < $offset) {
                    $end += strcspn($json, '"\\', $end);
                    if ($end >= $offset || $json[$end] === '"') {
                        break;
                    }
                    $end += 2;
                }
                if ($top >= 0 && $stack[$top][0] && $stack[$top][2]) {
                    $key = json_decode(substr($json, $i, $end - $i + 1));
                    $stack[$top][1] = is_string($key) ? $key : '';
                    $stack[$top][2] = false;
                }
                $i = $end + 1;

                continue;
            }
            if ($char === '{' || $char === '[') {
                $stack[] = [$char === '{', $char === '{' ? '' : 0, $char === '{'];
            } elseif ($char === '}' || $char === ']') {
                array_pop($stack);
            } elseif ($char === ',' && $top >= 0) {
                if ($stack[$top][0]) {
                    $stack[$top][2] = true;
                } else {
                    $stack[$top][1] = (int)$stack[$top][1] + 1;
                }
            }
            $i++;
        }
        $path = '';
        foreach ($stack as [, $key]) {
            $path .= '/' . str_replace(['~', '/'], ['~0', '~1'], (string)$key);
        }

        return $path;
    }
}
