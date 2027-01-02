<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\ReversiblePatch;

use MarkupCarve\Carve\Json\DeepJson;
use MarkupCarve\Carve\Json\TreeNumbers;
use MarkupCarve\Carve\Merge\Absent;
use MarkupCarve\Carve\Merge\JsonValue;
use stdClass;

/**
 * Pure functions over decoded JSON values for the tree change summary. Text is compared in UTF-16 code units and keys
 * in UTF-16 order, as carve-js compares its strings, so the engines pair and order records alike.
 *
 * @phpstan-import-type Json from \MarkupCarve\Carve\Merge\JsonValue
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

    private readonly JsonValue $json;

    public function __construct()
    {
        $this->json = new JsonValue();
    }

    /**
     * @param \stdClass|array<array-key, Json>|string|float|int|bool|null $value
     */
    public function signature(stdClass|array|string|float|int|bool|null $value): string
    {
        return (string)(new TreeNumbers())->encode($value, self::FLAGS, DeepJson::DEPTH);
    }

    public function pointer(string $key): string
    {
        return str_replace(['~', '/'], ['~0', '~1'], $key);
    }

    public function unescape(string $part): string
    {
        return str_replace(['~1', '~0'], ['/', '~'], $part);
    }

    /**
     * The member at `$key`, or null when the record has none.
     *
     * @return \stdClass|array<array-key, Json>|string|float|int|bool|null
     */
    public function get(stdClass $record, string $key): stdClass|array|string|float|int|bool|null
    {
        $value = $this->json->member($record, $key);

        return $value instanceof Absent ? null : $value;
    }

    /**
     * @return \MarkupCarve\Carve\Merge\Absent|\stdClass|array<array-key, Json>|string|float|int|bool|null
     */
    public function member(stdClass $record, string $key): Absent|stdClass|array|string|float|int|bool|null
    {
        return $this->json->member($record, $key);
    }

    /**
     * @return array<array-key, Json>
     */
    public function members(stdClass $record): array
    {
        return $this->json->members($record);
    }

    /**
     * Member names in JavaScript property order: array-index names ascending, then the rest as given.
     *
     * @param array<array-key, Json> $members
     *
     * @return array<int, string>
     */
    public function keyOrder(array $members): array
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
     * @param \stdClass|array<array-key, Json>|string|float|int|bool|null $value
     */
    public function textContent(stdClass|array|string|float|int|bool|null $value): string
    {
        if (is_array($value)) {
            $text = '';
            foreach ($value as $item) {
                $text .= $this->textContent($item);
            }

            return $text;
        }
        if (!$value instanceof stdClass) {
            return '';
        }
        if (($value->type ?? null) === 'text' && is_string($value->value ?? null)) {
            return $this->utf16($value->value);
        }

        return $this->textContent($this->get($value, 'children'));
    }

    /**
     * The value with every scalar replaced by its JavaScript `typeof` name and no geometry members.
     *
     * @param \stdClass|array<array-key, Json>|string|float|int|bool|null $value
     *
     * @return \stdClass|array<int, Json>|string
     */
    public function structure(stdClass|array|string|float|int|bool|null $value): stdClass|array|string
    {
        if (is_array($value)) {
            return array_map(fn ($item) => $this->structure($item), array_values($value));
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
        foreach ($this->members($value) as $key => $child) {
            if (!isset(self::GEOMETRY[$key])) {
                $out[$key] = $key === 'type' ? $child : $this->structure($child);
            }
        }

        return (object)$out;
    }

    /**
     * Shared head and tail length in UTF-16 code units, plus one when the shapes agree; 0 across node types.
     */
    public function likeness(Sibling $before, Sibling $after): int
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
     * @param string $left
     * @param string $right
     * @param \stdClass|array<array-key, Json>|string|float|int|bool|null $later
     */
    public function pathOrder(string $left, string $right, stdClass|array|string|float|int|bool|null $later): int
    {
        $a = explode('/', $left);
        $b = explode('/', $right);
        $parent = $later;
        $shared = min(count($a), count($b));
        for ($index = 1; $index < $shared; $index++) {
            $rawX = $this->unescape($a[$index]);
            $rawY = $this->unescape($b[$index]);
            if ($a[$index] === $b[$index]) {
                $parent = $this->child($parent, $rawX);

                continue;
            }
            if (is_array($parent)) {
                return (int)$a[$index] <=> (int)$b[$index];
            }

            return strcmp($this->utf16($rawX), $this->utf16($rawY)) < 0 ? -1 : 1;
        }

        return count($a) <=> count($b);
    }

    /**
     * @param \MarkupCarve\Carve\Merge\Absent|\stdClass|array<array-key, Json>|string|float|int|bool|null $parent
     * @param string $key
     *
     * @return \MarkupCarve\Carve\Merge\Absent|\stdClass|array<array-key, Json>|string|float|int|bool|null
     */
    private function child(
        Absent|stdClass|array|string|float|int|bool|null $parent,
        string $key,
    ): Absent|stdClass|array|string|float|int|bool|null {
        if (is_array($parent)) {
            return array_key_exists((int)$key, $parent) && ctype_digit($key) ? $parent[(int)$key] : Absent::Value;
        }

        return $parent instanceof stdClass ? $this->member($parent, $key) : Absent::Value;
    }

    private function utf16(string $text): string
    {
        return (string)mb_convert_encoding($text, 'UTF-16BE', 'UTF-8');
    }
}
