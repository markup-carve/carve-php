<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Json;

use MarkupCarve\Carve\Ast\BlockContent;
use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\Node as TypedNode;
use MarkupCarve\Carve\Ast\Value\CarveAnnotation;
use MarkupCarve\Carve\Ast\Value\CarveSource;
use MarkupCarve\Carve\Ast\Value\CarveStyleNode;
use MarkupCarve\Carve\Ast\Value\CarveStyleRoot;
use MarkupCarve\Carve\Ast\Value\DocumentData;
use MarkupCarve\Carve\Ast\Value\JsonValue;
use MarkupCarve\Carve\Node;
use ReflectionClass;
use ReflectionNamedType;
use ReflectionUnionType;
use stdClass;

/**
 * The codec between the readonly tree and its AST JSON shape (ast-schema.json). Each generated class is read once
 * from its constructor and documented parameter types, so the codec covers every kind the generator emits.
 *
 * @internal
 */
final class TypedTree
{
    private const JSON_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION
        | JSON_THROW_ON_ERROR;

    /**
     * Constructor parameters per class: name and the union members of the documented type.
     *
     * @var array<class-string, list<array{0: string, 1: list<string>}>>
     */
    private static array $plans = [];

    /**
     * The readonly form of an engine tree; positions take their lines and columns from the source.
     */
    public static function fromInternal(Node $root, ?string $source): Document
    {
        $value = json_decode(TreeEncoder::json($root, $source), false, 4096, JSON_THROW_ON_ERROR);
        assert($value instanceof stdClass);

        return self::document($value);
    }

    /**
     * The readonly form of a decoded AST JSON document.
     */
    public static function document(stdClass $value): Document
    {
        $node = self::node($value);
        if (!$node instanceof Document) {
            throw new TreeError('tree root is not a document', '');
        }

        return $node;
    }

    /**
     * The engine form of a readonly tree.
     */
    public static function toInternal(TypedNode $root): Node
    {
        return TreeDecoder::object(self::encodeNode($root));
    }

    /**
     * The AST JSON text of a readonly tree, members in constructor order.
     */
    public static function json(TypedNode $root): string
    {
        return json_encode(self::encodeNode($root), self::JSON_FLAGS);
    }

    public static function encodeNode(TypedNode $node): stdClass
    {
        $out = new stdClass();
        $out->type = $node->type()->value;
        foreach (get_object_vars($node) as $field => $item) {
            if ($item !== null) {
                $out->{$field} = self::encode($item);
            }
        }

        return $out;
    }

    /**
     * @param object|array<array-key, object|array<array-key, object|array|scalar|null>|scalar|null>|scalar $value
     *
     * @return \stdClass|array<array-key, \stdClass|array<array-key, \stdClass|array|scalar|null>|scalar|null>|scalar|null
     */
    private static function encode(object|array|string|int|float|bool $value): stdClass|array|string|int|float|bool|null
    {
        if (is_array($value)) {
            $out = [];
            foreach ($value as $key => $item) {
                $out[$key] = $item === null ? null : self::encode($item);
            }

            return array_is_list($out) ? $out : (object)$out;
        }
        if (!is_object($value)) {
            return $value;
        }
        if ($value instanceof TypedNode) {
            return self::encodeNode($value);
        }
        if ($value instanceof JsonValue) {
            /** @var \stdClass|array<array-key, \stdClass|array|scalar|null>|scalar|null $decoded */
            $decoded = json_decode($value->json, false, 4096, JSON_THROW_ON_ERROR);

            return $decoded;
        }
        $fields = get_object_vars($value);
        if (array_keys($fields) === ['items'] && is_array($fields['items'])) {
            $out = new stdClass();
            foreach ($fields['items'] as $key => $item) {
                $out->{$key} = self::encode($item);
            }

            return $out;
        }
        $out = new stdClass();
        foreach ($fields as $field => $item) {
            if ($item !== null) {
                $out->{$field} = self::encode($item);
            }
        }

        return $out;
    }

    private static function node(stdClass $value): TypedNode
    {
        $type = $value->type ?? null;
        if (!is_string($type)) {
            throw new TreeError('node without a type', '');
        }
        $class = self::nodeClass($type);
        $node = self::construct($class, $value);
        assert($node instanceof TypedNode);

        return $node;
    }

    /**
     * @return class-string
     */
    private static function nodeClass(string $type): string
    {
        $name = str_replace(' ', '', ucwords(str_replace(['_', '-'], ' ', $type)));
        $name = in_array($name, ['List', 'Include'], true) ? $name . 'Node' : $name;
        $class = 'MarkupCarve\\Carve\\Ast\\Generated\\' . $name;
        if (!class_exists($class)) {
            throw new TreeError('unknown node type ' . $type, '');
        }

        return $class;
    }

    /**
     * @param class-string $class
     */
    private static function construct(string $class, stdClass $value): object
    {
        $args = [];
        foreach (self::plan($class) as [$name, $types]) {
            if (property_exists($value, $name)) {
                $args[$name] = self::decode($types, $value->{$name}, $class);
            }
        }

        return new $class(...$args);
    }

    /**
     * @param list<string> $types
     * @param \stdClass|array<array-key, \stdClass|array|scalar|null>|scalar|null $value
     * @param class-string $owner
     *
     * @return object|array<array-key, object|array|scalar|null>|scalar|null
     */
    private static function decode(array $types, stdClass|array|string|int|float|bool|null $value, string $owner): object|array|string|int|float|bool|null
    {
        if ($value === null) {
            return null;
        }
        if ($types === [JsonValue::class]) {
            return new JsonValue(json_encode($value, self::JSON_FLAGS));
        }
        if (is_float($value) && !in_array('float', $types, true) && floor($value) === $value) {
            return (int)$value;
        }
        if (is_int($value) && !in_array('int', $types, true) && in_array('float', $types, true)) {
            return (float)$value;
        }
        if (is_array($value)) {
            return self::decodeList($types, $value, $owner);
        }
        if ($value instanceof stdClass) {
            return self::decodeObject($types, $value, $owner);
        }

        return $value;
    }

    /**
     * @param list<string> $types
     * @param array<array-key, \stdClass|array|scalar|null> $value
     * @param class-string $owner
     *
     * @return array<array-key, object|array|scalar|null>
     */
    private static function decodeList(array $types, array $value, string $owner): array
    {
        $item = null;
        foreach ($types as $type) {
            if (preg_match('/^array<int, (.+)>$/', $type, $m) === 1) {
                $item = self::union($m[1]);
            }
        }
        if ($item === null) {
            return $value;
        }
        $out = [];
        foreach ($value as $entry) {
            $out[] = self::decode($item, $entry, $owner);
        }

        return $out;
    }

    /**
     * @param list<string> $types
     * @param class-string $owner
     *
     * @return object|array<string, object|array|scalar|null>
     */
    private static function decodeObject(array $types, stdClass $value, string $owner): object|array
    {
        foreach ($types as $type) {
            if (preg_match('/^array<(?:string|array-key), (.+)>$/', $type, $m) === 1) {
                return self::decodeMap(self::union($m[1]), $value, $owner);
            }
        }
        foreach ($types as $type) {
            if (class_exists($type) || interface_exists($type)) {
                return self::decodeClass($type, $value, $owner);
            }
        }

        throw new TreeError('unexpected object in ' . $owner, '');
    }

    /**
     * @param list<string> $item
     * @param class-string $owner
     *
     * @return array<string, object|array|scalar|null>
     */
    private static function decodeMap(array $item, stdClass $value, string $owner): array
    {
        $out = [];
        foreach (get_object_vars($value) as $key => $entry) {
            $types = $item;
            if ($item === ['MarkupCarve\\Carve\\Ast\\Value\\DataValue']) {
                $types = [self::dataClass((string)$key, $owner)];
            }
            $out[(string)$key] = self::decode($types, $entry, $owner);
        }

        return $out;
    }

    /**
     * @param class-string $owner
     *
     * @return class-string
     */
    private static function dataClass(string $key, string $owner): string
    {
        return match ($key) {
            'carve.annotation' => CarveAnnotation::class,
            'carve.source' => CarveSource::class,
            'carve.style' => $owner === DocumentData::class ? CarveStyleRoot::class : CarveStyleNode::class,
            default => JsonValue::class,
        };
    }

    /**
     * @param class-string $class
     * @param class-string $owner
     */
    private static function decodeClass(string $class, stdClass $value, string $owner): object
    {
        if (is_a($class, TypedNode::class, true) || $class === BlockContent::class || $class === InlineContent::class) {
            return self::node($value);
        }
        $reflection = new ReflectionClass($class);
        if ($reflection->isAbstract()) {
            $kind = $value->kind ?? null;
            $variant = $class . str_replace(' ', '', ucwords(str_replace(['_', '-'], ' ', (string)$kind)));
            if (!is_string($kind) || !class_exists($variant)) {
                throw new TreeError('unknown variant of ' . $class . ' in ' . $owner, '');
            }
            $class = $variant;
        }
        $plan = self::plan($class);
        if (count($plan) === 1 && $plan[0][0] === 'items') {
            return new $class(self::decodeObject($plan[0][1], $value, $class));
        }

        return self::construct($class, $value);
    }

    /**
     * @param class-string $class
     *
     * @return list<array{0: string, 1: list<string>}>
     */
    private static function plan(string $class): array
    {
        if (isset(self::$plans[$class])) {
            return self::$plans[$class];
        }
        $constructor = (new ReflectionClass($class))->getConstructor();
        $docs = [];
        $comment = $constructor?->getDocComment();
        if (is_string($comment)) {
            preg_match_all('/@param\s+(.+?)\s+\$(\w+)/', $comment, $matches, PREG_SET_ORDER);
            foreach ($matches as $match) {
                $docs[$match[2]] = $match[1];
            }
        }
        $plan = [];
        foreach ($constructor?->getParameters() ?? [] as $parameter) {
            $name = $parameter->getName();
            $type = $docs[$name] ?? self::reflected($parameter->getType());
            $plan[] = [$name, self::union($type)];
        }

        return self::$plans[$class] = $plan;
    }

    private static function reflected(?\ReflectionType $type): string
    {
        if ($type instanceof ReflectionNamedType) {
            return ($type->allowsNull() && $type->getName() !== 'null' ? 'null|' : '') . $type->getName();
        }
        if ($type instanceof ReflectionUnionType) {
            return implode('|', array_map(static fn ($t): string => $t instanceof ReflectionNamedType ? $t->getName() : '', $type->getTypes()));
        }

        return '';
    }

    /**
     * The top-level members of a documented union, without `null` and leading backslashes.
     *
     * @return list<string>
     */
    private static function union(string $type): array
    {
        $parts = [];
        $depth = 0;
        $current = '';
        foreach (str_split($type) as $char) {
            $depth += match ($char) {
                '<', '{' => 1,
                '>', '}' => -1,
                default => 0,
            };
            if ($char === '|' && $depth === 0) {
                $parts[] = $current;
                $current = '';

                continue;
            }
            $current .= $char;
        }
        $parts[] = $current;
        $out = [];
        foreach ($parts as $part) {
            $part = ltrim(trim($part), '?\\');
            $part = str_replace('\\MarkupCarve', 'MarkupCarve', $part);
            if ($part !== 'null' && $part !== '') {
                $out[] = $part;
            }
        }

        return $out;
    }
}
