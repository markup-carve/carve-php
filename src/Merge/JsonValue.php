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
    public function equal(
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
            return is_array($b) && $this->equalLists($a, $b);
        }

        return $a instanceof stdClass && $b instanceof stdClass && $this->equalLists($this->members($a), $this->members($b));
    }

    /**
     * @param array<array-key, Json> $a
     * @param array<array-key, Json> $b
     */
    private function equalLists(array $a, array $b): bool
    {
        if (count($a) !== count($b)) {
            return false;
        }
        foreach ($a as $at => $item) {
            if (!array_key_exists($at, $b) || !$this->equal($item, $b[$at])) {
                return false;
            }
        }

        return true;
    }

    /**
     * A list is checked down to its records, which stay opaque, so the check costs the width of the list, not the
     * size of the tree.
     *
     * @phpstan-assert-if-true Json $value
     */
    public function isJson(mixed $value): bool
    {
        if (!is_array($value)) {
            return $value === null || $value instanceof stdClass || is_scalar($value);
        }
        foreach ($value as $member) {
            if (!$this->isJson($member)) {
                return false;
            }
        }

        return true;
    }

    /**
     * A JSON text as a decoded value, objects as `stdClass`.
     *
     * @return \stdClass|array<array-key, Json>|string|float|int|bool|null
     */
    public function decode(string $json): stdClass|array|string|float|int|bool|null
    {
        $value = json_decode($json, false, 100000, JSON_THROW_ON_ERROR);

        return $this->isJson($value) ? $value : null;
    }

    /**
     * @return array<array-key, Json>
     */
    public function members(stdClass $record): array
    {
        $out = [];
        foreach (get_object_vars($record) as $key => $value) {
            $out[$key] = $this->isJson($value) ? $value : null;
        }

        return $out;
    }

    /**
     * @return \MarkupCarve\Carve\Merge\Absent|\stdClass|array<array-key, Json>|string|float|int|bool|null
     */
    public function member(stdClass $record, string $key): Absent|stdClass|array|string|float|int|bool|null
    {
        if (!property_exists($record, $key)) {
            return Absent::Value;
        }
        $value = $record->{$key};

        return $this->isJson($value) ? $value : null;
    }

    /**
     * The member at `$key`, or `Absent::Value` when the list or record has none.
     *
     * @param array<array-key, Json> $list
     * @param string|int $key
     *
     * @return \MarkupCarve\Carve\Merge\Absent|\stdClass|array<array-key, Json>|string|float|int|bool|null
     */
    public function at(array $list, string|int $key): Absent|stdClass|array|string|float|int|bool|null
    {
        return array_key_exists($key, $list) ? $list[$key] : Absent::Value;
    }

    /**
     * The host identity `data["carve.identity"].id` of a node (C2-A-227), or null.
     *
     * @param \MarkupCarve\Carve\Merge\Absent|\stdClass|array<array-key, Json>|string|float|int|bool|null $value
     */
    public function id(Absent|stdClass|array|string|float|int|bool|null $value): ?string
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
    public function signature(stdClass|array|string|float|int|bool|null $value): string
    {
        return (string)json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    }

    public function pointer(string $path, string|int $key): string
    {
        return $path . '/' . str_replace(['~', '/'], ['~0', '~1'], (string)$key);
    }

    /**
     * @param array<array-key, Json> $items
     *
     * @return array<string, int> How often each signature occurs.
     */
    public function signatureCounts(array $items): array
    {
        $found = [];
        foreach ($items as $item) {
            $signature = $this->signature($item);
            $found[$signature] = ($found[$signature] ?? 0) + 1;
        }

        return $found;
    }
}
