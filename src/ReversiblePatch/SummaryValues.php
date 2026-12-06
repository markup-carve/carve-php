<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\ReversiblePatch;

use MarkupCarve\Carve\Merge\Absent;
use stdClass;

/**
 * Pure functions over decoded JSON values for the tree change summary. Text is compared in UTF-16 code units and keys
 * in UTF-16 order, as carve-js compares its strings, so the engines pair and order records alike.
 *
 * @phpstan-type Json \stdClass|array<mixed>|string|float|int|bool|null
 *
 * @internal
 */
final class SummaryValues
{
    /**
     * @var array<string, true>
     */
    public const GEOMETRY = ['pos' => true, 'segments' => true, 'srcByteLength' => true];

    /**
     * @var array<string, true>
     */
    public const OPAQUE = ['data' => true, 'attrs' => true, 'props' => true, 'payload' => true, 'resources' => true];

    private const FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

    /**
     * @phpstan-param Json $value
     */
    public static function signature(stdClass|array|string|float|int|bool|null $value): string
    {
        return (string)json_encode($value, self::FLAGS);
    }

    public static function pointer(string $key): string
    {
        return str_replace(['~', '/'], ['~0', '~1'], $key);
    }

    public static function unescape(string $part): string
    {
        return str_replace(['~1', '~0'], ['/', '~'], $part);
    }

    /**
     * Narrows a member of a decoded value to a JSON value.
     *
     * @phpstan-return Json
     */
    public static function item(mixed $value): stdClass|array|string|float|int|bool|null
    {
        return is_array($value) || $value instanceof stdClass || is_scalar($value) ? $value : null;
    }

    /**
     * @phpstan-return Json|\MarkupCarve\Carve\Merge\Absent
     */
    public static function member(stdClass $record, string $key): Absent|stdClass|array|string|float|int|bool|null
    {
        return property_exists($record, $key) ? self::item($record->{$key}) : Absent::Value;
    }

    /**
     * @return array<string, Json>
     */
    public static function members(stdClass $record): array
    {
        $out = [];
        foreach (get_object_vars($record) as $key => $value) {
            $out[(string)$key] = self::item($value);
        }

        return $out;
    }

    /**
     * Member names in JavaScript property order: array-index names ascending, then the rest as given.
     *
     * @param array<array-key, mixed> $members
     *
     * @return array<int, string>
     */
    public static function keyOrder(array $members): array
    {
        $indexes = [];
        $names = [];
        foreach (array_keys($members) as $key) {
            $key = (string)$key;
            if (preg_match('/^(0|[1-9][0-9]{0,9})$/D', $key) === 1 && (int)$key < 4294967295) {
                $indexes[] = $key;
            } else {
                $names[] = $key;
            }
        }
        usort($indexes, static fn (string $a, string $b): int => (int)$a <=> (int)$b);

        return [...$indexes, ...$names];
    }

    /**
     * The text of the `text` nodes under a value, as UTF-16BE bytes.
     *
     * @phpstan-param Json $value
     */
    public static function textContent(stdClass|array|string|float|int|bool|null $value): string
    {
        if (is_array($value)) {
            $text = '';
            foreach ($value as $item) {
                $text .= self::textContent(self::item($item));
            }

            return $text;
        }
        if (!$value instanceof stdClass) {
            return '';
        }
        if (($value->type ?? null) === 'text' && is_string($value->value ?? null)) {
            return self::utf16($value->value);
        }

        return self::textContent(self::item($value->children ?? null));
    }

    /**
     * The value with every scalar replaced by its JavaScript `typeof` name and no geometry members.
     *
     * @phpstan-param Json $value
     *
     * @return \stdClass|array<mixed>|string
     */
    public static function structure(stdClass|array|string|float|int|bool|null $value): stdClass|array|string
    {
        if (is_array($value)) {
            return array_map(static fn ($item) => self::structure(self::item($item)), array_values($value));
        }
        if (!$value instanceof stdClass) {
            return match (true) {
                is_string($value) => 'string',
                is_bool($value) => 'boolean',
                is_int($value), is_float($value) => 'number',
                default => 'object',
            };
        }
        $out = [];
        foreach (self::members($value) as $key => $child) {
            if (!isset(self::GEOMETRY[$key])) {
                $out[$key] = $key === 'type' ? $child : self::structure($child);
            }
        }

        return (object)$out;
    }

    /**
     * Shared head and tail length in UTF-16 code units, plus one when the shapes agree; 0 across node types.
     */
    public static function likeness(Sibling $before, Sibling $after): int
    {
        if ($before->type === null || $before->type !== $after->type) {
            return 0;
        }
        $left = $before->content;
        $right = $after->content;
        $leftLength = intdiv(strlen($left), 2);
        $rightLength = intdiv(strlen($right), 2);
        $prefix = 0;
        while ($prefix < $leftLength && $prefix < $rightLength && substr($left, 2 * $prefix, 2) === substr($right, 2 * $prefix, 2)) {
            $prefix++;
        }
        $suffix = 0;
        while (
            $suffix < $leftLength - $prefix && $suffix < $rightLength - $prefix
            && substr($left, 2 * ($leftLength - $suffix - 1), 2) === substr($right, 2 * ($rightLength - $suffix - 1), 2)
        ) {
            $suffix++;
        }

        return $prefix + $suffix + (int)($before->shape === $after->shape);
    }

    /**
     * Document order of two pointers in the later tree: list indexes numerically, member names in UTF-16 order.
     *
     * @phpstan-param Json $later
     */
    public static function pathOrder(string $left, string $right, stdClass|array|string|float|int|bool|null $later): int
    {
        $a = explode('/', $left);
        $b = explode('/', $right);
        $parent = $later;
        $shared = min(count($a), count($b));
        for ($index = 1; $index < $shared; $index++) {
            $rawX = self::unescape($a[$index]);
            $rawY = self::unescape($b[$index]);
            if ($a[$index] === $b[$index]) {
                $parent = self::child($parent, $rawX);

                continue;
            }
            if (is_array($parent)) {
                return (int)$a[$index] <=> (int)$b[$index];
            }

            return strcmp(self::utf16($rawX), self::utf16($rawY)) < 0 ? -1 : 1;
        }

        return count($a) <=> count($b);
    }

    /**
     * @phpstan-param Json|\MarkupCarve\Carve\Merge\Absent $parent
     *
     * @phpstan-return Json|\MarkupCarve\Carve\Merge\Absent
     */
    private static function child(
        Absent|stdClass|array|string|float|int|bool|null $parent,
        string $key,
    ): Absent|stdClass|array|string|float|int|bool|null {
        if (is_array($parent)) {
            return array_key_exists((int)$key, $parent) && ctype_digit($key) ? self::item($parent[(int)$key]) : Absent::Value;
        }

        return $parent instanceof stdClass ? self::member($parent, $key) : Absent::Value;
    }

    private static function utf16(string $text): string
    {
        return (string)mb_convert_encoding($text, 'UTF-16BE', 'UTF-8');
    }
}
