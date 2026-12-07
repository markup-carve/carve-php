<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Lint;

use BackedEnum;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Ast\Value\JsonValue;
use MarkupCarve\Carve\Ast\Value\Position;
use MarkupCarve\Carve\Json\TreeEncoder;

/**
 * The data rules (C2-W-103) name node fields by their AST JSON path, as `node.attrs.id` or `node.children.-1.type`.
 * This reads such a path on readonly nodes, and gives a value the path ends on in its AST JSON form.
 *
 * @internal
 */
final class NodeJson
{
    /**
     * One step of a path: a field of a node or value object, a member of a JSON payload or map, or a list index, which
     * counts from the end when negative. A node or value object the step lands on stays as it is; `value()` gives
     * its JSON form.
     */
    public static function part(mixed $value, string $part): mixed
    {
        if (is_array($value)) {
            $index = ctype_digit($part) || (str_starts_with($part, '-') && ctype_digit(substr($part, 1))) ? (int)$part : $part;
            if (is_int($index) && $index < 0 && array_is_list($value)) {
                $index += count($value);
            }

            return $value[$index] ?? null;
        }
        if ($value instanceof Node) {
            return $part === 'type' ? $value->type()->value : self::nodeField($value, $part);
        }
        if ($value instanceof JsonValue) {
            return self::part(json_decode($value->json, true, 4096, JSON_THROW_ON_ERROR), $part);
        }
        if ($value instanceof Attributes) {
            return self::attributes($value)[$part] ?? null;
        }
        if (!is_object($value) || $value instanceof BackedEnum) {
            return null;
        }
        $fields = (array)$value;
        if (array_keys($fields) === ['items'] && is_array($fields['items'])) {
            return self::part($fields['items'], $part);
        }

        return $fields[$part] ?? null;
    }

    /**
     * Copies the value at `$parts` into `$target` under the same path, as copying it from the AST JSON of `$source`
     * would; only the value the path ends on takes its JSON form.
     *
     * @param mixed $source
     * @param list<string> $parts
     * @param array<string, mixed> $target
     */
    public static function copy(mixed $source, array $parts, array &$target): void
    {
        $last = count($parts) - 1;
        $into = &$target;
        foreach ($parts as $depth => $key) {
            $source = self::members($source);
            if (is_array($source)) {
                // A negative index counts from the end of a list; the copy keeps the real index, so the list keeps
                // its length.
                $at = str_starts_with($key, '-') && ctype_digit(substr($key, 1)) && array_is_list($source)
                    ? count($source) + (int)$key : $key;
                if (!array_key_exists($at, $source)) {
                    return;
                }
                $value = $source[$at];
            } else {
                // The JSON form of a node or value object leaves out exactly the fields this reads as null.
                $at = $key;
                $value = self::part($source, $key);
                if ($value === null) {
                    return;
                }
            }
            if ($depth === $last) {
                $into[$at] = self::value($value);

                return;
            }
            $value = self::members($value);
            if (!is_array($value) && (!is_object($value) || $value instanceof BackedEnum)) {
                return;
            }
            if (!is_array($into[$at] ?? null)) {
                $into[$at] = [];
            }
            $source = $value;
            $into = &$into[$at];
        }
    }

    /**
     * A JSON payload decoded and a map as its items, so a path indexes them as the JSON form does.
     */
    private static function members(mixed $value): mixed
    {
        if ($value instanceof JsonValue) {
            return json_decode($value->json, true, 4096, JSON_THROW_ON_ERROR);
        }
        if (is_object($value) && !$value instanceof Node && !$value instanceof Attributes && !$value instanceof BackedEnum) {
            $fields = (array)$value;
            if (array_keys($fields) === ['items'] && is_array($fields['items'])) {
                return $fields['items'];
            }
        }

        return $value;
    }

    /**
     * The AST JSON form of a value a path landed on, equal to what the tree encoder writes for it.
     */
    public static function value(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map(self::value(...), $value);
        }
        if (is_float($value)) {
            // An integral float reads back as the integer its JSON text decodes to.
            return json_decode((string)json_encode($value));
        }
        if (!is_object($value)) {
            return $value;
        }
        if ($value instanceof Node) {
            return self::node($value);
        }
        if ($value instanceof Position) {
            return self::position($value);
        }
        if ($value instanceof JsonValue) {
            return json_decode($value->json, true, 4096, JSON_THROW_ON_ERROR);
        }
        if ($value instanceof BackedEnum) {
            return $value->value;
        }
        if ($value instanceof Attributes) {
            return self::attributes($value);
        }
        $fields = (array)$value;
        if (array_keys($fields) === ['items'] && is_array($fields['items'])) {
            return self::value($fields['items']);
        }
        $out = [];
        foreach ($fields as $field => $item) {
            if ($item !== null) {
                $out[$field] = self::value($item);
            }
        }

        return $out;
    }

    /**
     * A field as the encoder keeps it: an unset field, or an empty one the encoder omits, reads as absent.
     */
    private static function nodeField(Node $node, string $field): mixed
    {
        if (!property_exists($node, $field)) {
            return null;
        }
        $value = $node->{$field};
        if ($value === [] && isset(TreeEncoder::OMIT_EMPTY[$field])) {
            return null;
        }

        return $value instanceof BackedEnum ? $value->value : $value;
    }

    /**
     * @return array<string, mixed>
     */
    public static function node(Node $node): array
    {
        $fields = (array)$node;
        $out = ['type' => $node->type()->value];
        foreach ($fields as $key => $item) {
            if ($item === null || $key === 'children' || $key === 'pos' || ($item === [] && isset(TreeEncoder::OMIT_EMPTY[$key]))) {
                continue;
            }
            $out[(string)$key] = self::value($item);
        }
        if (is_array($fields['children'] ?? null)) {
            $out['children'] = self::value($fields['children']);
        }
        if (($fields['pos'] ?? null) instanceof Position) {
            $out['pos'] = self::position($fields['pos']);
        }

        return $out;
    }

    /**
     * @return array<string, int|string>
     */
    private static function position(Position $pos): array
    {
        $out = [
            'startLine' => $pos->startLine,
            'endLine' => $pos->endLine,
            'startColumn' => $pos->startColumn,
            'endColumn' => $pos->endColumn,
            'startOffset' => $pos->startOffset,
            'endOffset' => $pos->endOffset,
        ];
        if ($pos->file !== null) {
            $out['file'] = $pos->file;
        }

        return $out;
    }

    /**
     * @return array{id?: string, classes?: array<int, string>, keyValues?: array<int, array{string, string}>}
     */
    private static function attributes(Attributes $attrs): array
    {
        $out = [];
        if ($attrs->id !== null) {
            $out['id'] = $attrs->id;
        }
        if ($attrs->classes !== null && $attrs->classes !== []) {
            $out['classes'] = $attrs->classes;
        }
        if ($attrs->keyValues !== null && $attrs->keyValues !== []) {
            $out['keyValues'] = $attrs->keyValues;
        }

        return $out;
    }
}
