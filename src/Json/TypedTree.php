<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Json;

use InvalidArgumentException;
use MarkupCarve\Carve\Ast\BlockContent;
use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\Node as TypedNode;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Ast\Value\JsonValue;
use MarkupCarve\Carve\Ast\Value\Position;
use MarkupCarve\Carve\Writer\HeapPages;
use ReflectionClass;
use stdClass;
use TypeError;
use ValueError;
use function array_key_exists;
use function count;
use function in_array;
use function is_array;
use function is_float;
use function is_int;
use function is_string;

/**
 * The codec between the readonly tree and its AST JSON shape (ast-schema.json). Each generated class is read once
 * from its constructor and documented parameter types, so the codec covers every kind the generator emits.
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 *
 * @internal
 */
final class TypedTree
{
    use TypedTreeConversion;

    /**
     * @var int
     */
    private const RELEASE_EVERY = 4096;

    private const INT_MIN = -9.2233720368547758E18;

    /**
     * The values whose strings the engine reader kept as they are, NUL included.
     *
     * @var array<class-string, true>
     */
    private const RAW_STRING_OWNERS = [Attributes::class => true, Position::class => true];

    private const JSON_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION
        | JSON_THROW_ON_ERROR;

    /**
     * Constructor parameters per class: name and the union members of the documented type.
     *
     * @var array<class-string, list<array{0: string, 1: list<string>}>>
     */
    private static array $plans = [];

    /**
     * @var array<string, class-string>
     */
    private static array $classes = [];

    /**
     * The fields each class holds, with the `type` of a node and the `kind` of a variant.
     *
     * @var array<class-string, array<string, true>>
     */
    private static array $fields = [];

    /**
     * Item types of a documented list type, by the type.
     *
     * @var array<string, list<string>|null>
     */
    private static array $listItems = [];

    /**
     * The enum class a documented type names, or false, by the type.
     *
     * @var array<string, class-string<\BackedEnum>|false>
     */
    private static array $enums = [];

    /**
     * Node fields that hold no nodes: their values are read as they are.
     *
     * @var array<string, true>
     */
    private const UNWALKED = TreeDepth::OPAQUE_FIELDS + ['attrs' => true, 'pos' => true, 'metadata' => true];

    private int $converted = 0;

    /**
     * @param bool $readsJson Whether the values come from tree JSON, where a NUL reads as U+FFFD.
     * @param bool $strict
     */
    private function __construct(private readonly bool $readsJson = false, private readonly bool $strict = false)
    {
    }

    /**
     * The readonly form of a document in the encoder's array form, as `document()` reads its JSON text, built child
     * first: each node array leaves its parent before it is read, so the arrays are released while the nodes are built
     * and no decoded copy is held. Node kinds may be `NodeType` cases. The arrays are emptied.
     *
     * @param array<array-key, DecodedValue> $tree
     *
     * @throws \MarkupCarve\Carve\Json\CarveTreeError
     */
    public static function consumeArray(array &$tree): Document
    {
        $node = (new self(true, true))->taken($tree);
        if (!$node instanceof Document) {
            throw new CarveTreeError('', TreeErrorReason::NotATree, 'tree root is not a document');
        }

        return $node;
    }

    /**
     * @param array<array-key, DecodedValue> $value
     */
    private function taken(array &$value): TypedNode
    {
        foreach (array_keys($value) as $key) {
            if (!is_array($value[$key]) || isset(self::UNWALKED[$key])) {
                continue;
            }
            $field = $value[$key];
            $value[$key] = null;
            try {
                if ($this->isNode($field)) {
                    $value[$key] = $this->taken($field);

                    continue;
                }
                $this->takeItems($field);
            } catch (CarveTreeError $e) {
                throw new CarveTreeError('/' . $key . $e->path, $e->reason, '', $e);
            }
            $value[$key] = $field;
        }
        if (($value['type'] ?? null) instanceof NodeType) {
            $value['type'] = $value['type']->value;
        }
        $node = $this->node($value);
        $value = [];
        // The pages the released arrays leave go back to the allocator for the readonly nodes.
        if (++$this->converted % self::RELEASE_EVERY === 0) {
            HeapPages::release();
        }

        return $node;
    }

    /**
     * A list or map with the node arrays in it read, at any depth.
     *
     * @param array<array-key, DecodedValue> $items
     */
    private function takeItems(array &$items): void
    {
        foreach (array_keys($items) as $key) {
            $item = $items[$key];
            if (!is_array($item)) {
                continue;
            }
            $items[$key] = null;
            try {
                if ($this->isNode($item)) {
                    $items[$key] = $this->taken($item);

                    continue;
                }
                $this->takeItems($item);
            } catch (CarveTreeError $e) {
                throw new CarveTreeError('/' . $key . $e->path, $e->reason, '', $e);
            }
            $items[$key] = $item;
        }
    }

    /**
     * @param array<array-key, DecodedValue> $value
     */
    private function isNode(array $value): bool
    {
        $type = $value['type'] ?? null;

        return is_string($type) || $type instanceof NodeType;
    }

    /**
     * @param \stdClass|array<array-key, mixed> $value A decoded JSON object, or the engine encoder's array form of one.
     *
     * @throws \MarkupCarve\Carve\Json\CarveTreeError
     */
    private function node(stdClass|array $value): TypedNode
    {
        $type = is_array($value) ? $value['type'] ?? null : $value->type ?? null;
        // A decoded plain text node, the most common one, is read without the constructor plan.
        if (
            $type === NodeType::Text->value && $value instanceof stdClass && is_string($value->value ?? null)
            && count(get_object_vars($value)) === 2
        ) {
            return new Text($this->text($value->value, Text::class));
        }
        if (!is_string($type)) {
            throw new CarveTreeError('', TreeErrorReason::InvalidValue, 'node without a type');
        }
        $class = self::$classes[$type] ??= $this->nodeClass($type);
        $node = $this->construct($class, $value);
        assert($node instanceof TypedNode);

        return $node;
    }

    /**
     * @param class-string $class
     * @param \stdClass|array<array-key, mixed> $value
     */
    private function construct(string $class, stdClass|array $value): object
    {
        $args = [];
        if (is_array($value) && $this->strict) {
            return $this->constructChecked($class, $value);
        }
        if (is_array($value)) {
            foreach ($this->plan($class) as [$name, $types]) {
                if (array_key_exists($name, $value)) {
                    $args[$name] = $this->decode($types, $value[$name], $class);
                }
            }

            return new $class(...$args);
        }
        foreach ($this->plan($class) as [$name, $types]) {
            if (property_exists($value, $name)) {
                // Taken out of the decoded object, so each decoded node is freed once its readonly node exists.
                $field = $value->{$name};
                unset($value->{$name});
                $args[$name] = $this->decode($types, $field, $class);
            }
        }

        return new $class(...$args);
    }

    /**
     * `construct()` of an array that only fields of `$class` may hold, as the schema allows; a refused field names its
     * pointer below the value.
     *
     * @param class-string $class
     * @param array<array-key, DecodedValue> $value
     *
     * @throws \MarkupCarve\Carve\Json\CarveTreeError
     */
    private function constructChecked(string $class, array $value): object
    {
        $fields = self::$fields[$class] ??= array_fill_keys(array_column($this->plan($class), 0), true)
            + ['type' => true, 'kind' => true];
        foreach ($value as $key => $_) {
            if (!isset($fields[$key])) {
                throw new CarveTreeError('/' . $key, TreeErrorReason::UnknownField);
            }
        }
        $args = [];
        foreach ($this->plan($class) as [$name, $types]) {
            if (!array_key_exists($name, $value)) {
                continue;
            }
            try {
                $args[$name] = $this->decode($types, $value[$name], $class);
            } catch (CarveTreeError $e) {
                throw new CarveTreeError('/' . $name . $e->path, $e->reason, '', $e);
            } catch (TypeError|ValueError|InvalidArgumentException $e) {
                throw new CarveTreeError('/' . $name, TreeErrorReason::InvalidValue, $e->getMessage(), $e);
            }
        }
        try {
            return new $class(...$args);
        } catch (TypeError|ValueError|InvalidArgumentException $e) {
            // The schema refuses what the constructor refuses: a wrong type, a value out of its set, a missing field.
            throw new CarveTreeError('', TreeErrorReason::InvalidValue, $e->getMessage(), $e);
        }
    }

    /**
     * A decoded JSON value (`mixed`, as `json_decode()` gives it) as the constructor argument its documented type names.
     * In the encoder's array form an object is an array with string keys.
     *
     * @param list<string> $types
     * @param mixed $value
     * @param class-string $owner
     */
    private function decode(array $types, mixed &$value, string $owner): mixed
    {
        if ($value === null || $value instanceof TypedNode) {
            return $value;
        }
        if ($types === [JsonValue::class]) {
            return new JsonValue($this->jsonValue($value));
        }
        if (is_float($value) && floor($value) === $value && $value >= self::INT_MIN && $value < -self::INT_MIN) {
            // The JSON text spells an integral number without a fraction, so it reads back as an integer where PHP has one.
            $value = (int)$value;
        }
        if (is_int($value) && !in_array('int', $types, true) && in_array('float', $types, true)) {
            return (float)$value;
        }
        if (is_string($value)) {
            $enum = self::$enums[$types[0] ?? ''] ??= $this->enumClass($types[0] ?? '');

            // The tree JSON is schema-checked and the engine writes schema values, so `from()` never throws here.
            return $enum === false ? $this->text($value, $owner) : $enum::from($value);
        }
        if (is_array($value)) {
            return $value === [] || array_is_list($value)
                ? $this->decodeArray($types, $value, $owner)
                : $this->decodeObject($types, $value, $owner);
        }
        if ($value instanceof stdClass) {
            return $this->decodeObject($types, $value, $owner);
        }

        return $value;
    }

    /**
     * An empty array is an empty object where the field holds one.
     *
     * @param list<string> $types
     * @param array<array-key, mixed> $value
     * @param class-string $owner
     *
     * @return object|array<array-key, mixed>
     */
    private function decodeArray(array $types, array &$value, string $owner): object|array
    {
        if ($value === [] && $this->listItem($types) === null && $this->objectType($types)) {
            return $this->decodeObject($types, $value, $owner);
        }

        return $this->decodeList($types, $value, $owner);
    }

    /**
     * @param list<string> $types
     *
     * @return list<string>|null
     */
    private function listItem(array $types): ?array
    {
        $key = implode('|', $types);
        if (!array_key_exists($key, self::$listItems)) {
            $item = null;
            foreach ($types as $type) {
                if (preg_match('/^array<int, (.+)>$/', $type, $m) === 1) {
                    $item = $this->union($m[1]);
                }
            }
            self::$listItems[$key] = $item;
        }

        return self::$listItems[$key];
    }

    /**
     * @param list<string> $types
     * @param array<array-key, mixed> $value
     * @param class-string $owner
     *
     * @return array<array-key, mixed>
     */
    private function decodeList(array $types, array &$value, string $owner): array
    {
        $item = $this->listItem($types);
        if ($item === null) {
            return array_map(fn (mixed $entry): mixed => is_string($entry) ? $this->text($entry, $owner) : $entry, $value);
        }
        // The children of an engine node arrive as readonly nodes; a copy of a long list would hold it twice.
        $nodes = $value !== [];
        foreach ($value as $entry) {
            if (!$entry instanceof TypedNode) {
                $nodes = false;

                break;
            }
        }
        if ($nodes) {
            return $value;
        }
        $out = [];
        for ($key = 0, $length = count($value); $key < $length; $key++) {
            $entry = $value[$key];
            unset($value[$key]);
            $out[] = $this->decode($item, $entry, $owner);
        }

        return $out;
    }

    /**
     * @param list<string> $types
     * @param \stdClass|array<array-key, mixed> $value
     * @param class-string $owner
     *
     * @throws \MarkupCarve\Carve\Json\CarveTreeError
     *
     * @return object|array<string, mixed>
     */
    private function decodeObject(array $types, stdClass|array $value, string $owner): object|array
    {
        foreach ($types as $type) {
            if (preg_match('/^array<(?:string|array-key), (.+)>$/', $type, $m) === 1) {
                return $this->decodeMap($this->union($m[1]), $value, $owner);
            }
        }
        foreach ($types as $type) {
            if (class_exists($type) || interface_exists($type)) {
                return $this->decodeClass($type, $value, $owner);
            }
        }

        throw new CarveTreeError('', TreeErrorReason::InvalidValue, 'unexpected object in ' . $owner);
    }

    /**
     * A string value as the tree holds it: in tree JSON a NUL becomes U+FFFD outside attributes and positions, as the
     * engine reader reads it.
     *
     * @param string $value
     * @param class-string $owner
     */
    private function text(string $value, string $owner): string
    {
        if ($this->readsJson && !isset(self::RAW_STRING_OWNERS[$owner]) && str_contains($value, "\0")) {
            $value = str_replace("\0", "\u{FFFD}", $value);
        }

        return self::utf8($value);
    }

    /**
     * A string as the JSON text spells it: malformed UTF-8 becomes U+FFFD, as the encoder's text does.
     */
    private static function utf8(string $value): string
    {
        if (mb_check_encoding($value, 'UTF-8')) {
            return $value;
        }
        $decoded = json_decode((string)(new TreeNumbers())->encode($value, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE));

        return is_string($decoded) ? $decoded : '';
    }

    /**
     * @param class-string $class
     * @param \stdClass|array<array-key, mixed> $value
     * @param class-string $owner
     *
     * @throws \MarkupCarve\Carve\Json\CarveTreeError
     */
    private function decodeClass(string $class, stdClass|array $value, string $owner): object
    {
        if (is_a($class, TypedNode::class, true) || $class === BlockContent::class || $class === InlineContent::class) {
            return $this->node($value);
        }
        $reflection = new ReflectionClass($class);
        if ($reflection->isAbstract()) {
            $kind = is_array($value) ? $value['kind'] ?? null : $value->kind ?? null;
            $variant = is_string($kind) ? $class . str_replace(' ', '', ucwords(str_replace(['_', '-'], ' ', $kind))) : '';
            if (!class_exists($variant)) {
                throw new CarveTreeError('', TreeErrorReason::InvalidValue, 'unknown variant of ' . $class . ' in ' . $owner);
            }
            $class = $variant;
        }
        $plan = $this->plan($class);
        if (count($plan) === 1 && $plan[0][0] === 'items') {
            return new $class($this->decodeObject($plan[0][1], $value, $class));
        }

        return $this->construct($class, $value);
    }

    /**
     * @param class-string $class
     *
     * @return list<array{0: string, 1: list<string>}>
     */
    private function plan(string $class): array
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
            $type = $docs[$name] ?? $this->reflected($parameter->getType());
            $plan[] = [$name, $this->union($type)];
        }

        return self::$plans[$class] = $plan;
    }
}
