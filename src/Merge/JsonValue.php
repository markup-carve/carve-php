<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Merge;

use stdClass;

/**
 * Equality, identity and signatures of decoded JSON values; an object is a `stdClass`, as `json_decode()` gives it.
 *
 * @phpstan-type Json \stdClass|array<array-key, Json>|string|float|int|bool|null
 * @internal
 */
final class JsonValue
{
    /**
     * @param \MarkupCarve\Carve\Merge\Absent|\stdClass|array<array-key, Json>|string|float|int|bool|null $a
     * @param \MarkupCarve\Carve\Merge\Absent|\stdClass|array<array-key, Json>|string|float|int|bool|null $b
     */
    public static function equal(
        Absent|stdClass|array|string|float|int|bool|null $a,
        Absent|stdClass|array|string|float|int|bool|null $b,
    ): bool {
        if ($a === $b) {
            return true;
        }
        if ((is_int($a) || is_float($a)) && (is_int($b) || is_float($b))) {
            return $a == $b;
        }
        if (is_array($a)) {
            return is_array($b) && self::equalLists($a, $b);
        }

        return $a instanceof stdClass && $b instanceof stdClass && self::equalRecords($a, $b);
    }

    /**
     * @param array<array-key, Json> $a
     * @param array<array-key, Json> $b
     */
    private static function equalLists(array $a, array $b): bool
    {
        if (count($a) !== count($b)) {
            return false;
        }
        foreach ($a as $at => $item) {
            if (!self::equal(self::item($item), self::item($b[$at]))) {
                return false;
            }
        }

        return true;
    }

    private static function equalRecords(stdClass $a, stdClass $b): bool
    {
        $left = get_object_vars($a);
        $right = get_object_vars($b);
        if (count($left) !== count($right)) {
            return false;
        }
        foreach ($left as $key => $item) {
            if (!array_key_exists($key, $right) || !self::equal(self::item($item), self::item($right[$key]))) {
                return false;
            }
        }

        return true;
    }

    /**
     * Narrows a member of a decoded value to the JSON value types. A list is checked down to its records, which stay
     * opaque, so the check costs the width of the list, not the size of the tree.
     *
     * @return Json
     */
    public static function item(mixed $value): stdClass|array|string|float|int|bool|null
    {
        return self::isJson($value) ? $value : null;
    }

    /**
     * @phpstan-assert-if-true Json $value
     */
    public static function isJson(mixed $value): bool
    {
        if (!is_array($value)) {
            return $value === null || $value instanceof stdClass || is_string($value) || is_int($value) || is_float($value) || is_bool($value);
        }
        foreach ($value as $member) {
            if (!self::isJson($member)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The member at `$key`, or `Absent::Value` when the list or record has none.
     *
     * @param array<array-key, Json> $list
     * @param string|int $key
     *
     * @return \MarkupCarve\Carve\Merge\Absent|\stdClass|array<array-key, Json>|string|float|int|bool|null
     */
    public static function at(array $list, string|int $key): Absent|stdClass|array|string|float|int|bool|null
    {
        return array_key_exists($key, $list) ? self::item($list[$key]) : Absent::Value;
    }

    /**
     * The host identity `data["carve.identity"].id` of a node (C2-A-227), or null.
     *
     * @param \MarkupCarve\Carve\Merge\Absent|\stdClass|array<array-key, Json>|string|float|int|bool|null $value
     */
    public static function id(Absent|stdClass|array|string|float|int|bool|null $value): ?string
    {
        if (!$value instanceof stdClass) {
            return null;
        }
        $data = $value->data ?? null;
        $identity = $data instanceof stdClass ? ($data->{'carve.identity'} ?? null) : null;
        $id = $identity instanceof stdClass ? ($identity->id ?? null) : null;

        return is_string($id) ? $id : null;
    }

    /**
     * @param \stdClass|array<array-key, Json>|string|float|int|bool|null $value
     */
    public static function signature(stdClass|array|string|float|int|bool|null $value): string
    {
        return (string)json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    }

    public static function pointer(string $path, string|int $key): string
    {
        return $path . '/' . str_replace(['~', '/'], ['~0', '~1'], (string)$key);
    }

    /**
     * @param array<null|bool|int|float|string|array<array-key, Json>|\stdClass> $items
     *
     * @return array<string, int> How often each signature occurs.
     */
    public static function signatureCounts(array $items): array
    {
        $found = [];
        foreach ($items as $item) {
            $signature = self::signature($item);
            $found[$signature] = ($found[$signature] ?? 0) + 1;
        }

        return $found;
    }
}
