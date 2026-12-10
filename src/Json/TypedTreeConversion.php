<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Json;

use BackedEnum;
use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Node as TypedNode;
use MarkupCarve\Carve\Ast\Value\CarveAnnotation;
use MarkupCarve\Carve\Ast\Value\CarveSource;
use MarkupCarve\Carve\Ast\Value\CarveStyleNode;
use MarkupCarve\Carve\Ast\Value\CarveStyleRoot;
use MarkupCarve\Carve\Ast\Value\DocumentData;
use MarkupCarve\Carve\Ast\Value\JsonValue;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Writer\HeapPages;
use ReflectionNamedType;
use ReflectionType;
use ReflectionUnionType;
use stdClass;
use function in_array;
use function is_array;
use function is_object;

/**
 * A cohesive part of the typed tree codec.
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 *
 * @internal
 */
trait TypedTreeConversion
{
    /**
     * The readonly form of an engine tree; positions take their lines and columns from the source.
     *
     * @throws \MarkupCarve\Carve\Json\CarveTreeError
     */
    public static function fromInternal(Node $root, ?string $source): Document
    {
        $node = (new self())->node((new TreeEncoder())->encode($root, $source));
        if (!$node instanceof Document) {
            throw new CarveTreeError('', TreeErrorReason::NotATree, 'tree root is not a document');
        }

        return $node;
    }

    /**
     * The readonly form of a decoded AST JSON document.
     *
     * @throws \MarkupCarve\Carve\Json\CarveTreeError
     */
    public static function document(stdClass $value): Document
    {
        $node = (new self(true))->node($value);
        if (!$node instanceof Document) {
            throw new CarveTreeError('', TreeErrorReason::NotATree, 'tree root is not a document');
        }

        return $node;
    }

    /**
     * The readonly form of an engine tree without positions, built child first: each engine child is released once
     * its readonly node exists, so a large tree is never held twice in full. The engine tree loses its children.
     *
     * @throws \MarkupCarve\Carve\Json\CarveTreeError
     */
    public static function consumeInternal(Node $root): Document
    {
        $node = (new self())->engineNode($root);
        if (!$node instanceof Document) {
            throw new CarveTreeError('', TreeErrorReason::NotATree, 'tree root is not a document');
        }

        return $node;
    }

    /**
     * The readonly node of one node in the engine encoder's array form.
     *
     * @param array<string, mixed> $encoded
     */
    public static function fromEncoded(array $encoded): TypedNode
    {
        return (new self())->node($encoded);
    }

    /**
     * The engine form of a readonly tree.
     */
    public static function toInternal(TypedNode $root): Node
    {
        return TreeDecoder::object((new self())->encodeNode($root));
    }

    /**
     * The AST JSON text of a readonly tree, members in constructor order.
     */
    public static function json(TypedNode $root): string
    {
        return json_encode((new self())->encodeNode($root), self::JSON_FLAGS);
    }

    private function encodeNode(TypedNode $node): stdClass
    {
        $out = new stdClass();
        $out->type = $node->type()->value;
        foreach (get_object_vars($node) as $field => $item) {
            if ($item !== null && $field !== 'id') {
                $out->{$field} = $this->encode($item);
            }
        }
        // `id` is declared on the base node, so it comes first in the fields; the constructor takes it last.
        if ($node->id !== null) {
            $out->id = $node->id;
        }

        return $out;
    }

    /**
     * JSON values: `mixed` is the honest type of a field read through `get_object_vars()`.
     */
    private function encode(mixed $value): mixed
    {
        if (is_array($value)) {
            $out = [];
            foreach ($value as $key => $item) {
                $out[$key] = $this->encode($item);
            }

            return array_is_list($out) ? $out : (object)$out;
        }
        if (!is_object($value)) {
            return $value;
        }
        if ($value instanceof TypedNode) {
            return $this->encodeNode($value);
        }
        if ($value instanceof JsonValue) {
            return json_decode($value->json, false, 4096, JSON_THROW_ON_ERROR);
        }
        if ($value instanceof BackedEnum) {
            return $value->value;
        }
        $fields = get_object_vars($value);
        if (array_keys($fields) === ['items'] && is_array($fields['items'])) {
            $out = new stdClass();
            foreach ($fields['items'] as $key => $item) {
                $out->{$key} = $this->encode($item);
            }

            return $out;
        }
        $out = new stdClass();
        foreach ($fields as $field => $item) {
            if ($item !== null) {
                $out->{$field} = $this->encode($item);
            }
        }

        return $out;
    }

    private function engineNode(Node $node): TypedNode
    {
        $children = null;
        if ($node->children !== null) {
            $children = [];
            foreach (array_keys($node->children) as $at) {
                $child = $node->children[$at];
                unset($node->children[$at]);
                $children[] = $this->engineNode($child);
                // The pages the released engine nodes leave go back to the allocator for the readonly nodes.
                if (++$this->converted % self::RELEASE_EVERY === 0) {
                    HeapPages::release();
                }
            }
        }
        $value = (new TreeEncoder())->encode($node, null);
        if ($children !== null) {
            $value['children'] = $children;
        }

        return $this->node($value);
    }

    /**
     * @throws \MarkupCarve\Carve\Json\CarveTreeError
     *
     * @return class-string
     */
    private function nodeClass(string $type): string
    {
        $name = str_replace(' ', '', ucwords(str_replace(['_', '-'], ' ', $type)));
        $name = in_array($name, ['List', 'Include'], true) ? $name . 'Node' : $name;
        $class = 'MarkupCarve\\Carve\\Ast\\Generated\\' . $name;
        if (!class_exists($class)) {
            throw new CarveTreeError('', TreeErrorReason::UnknownNodeType, 'unknown node type ' . $type);
        }

        return $class;
    }

    /**
     * @return class-string<\BackedEnum>|false
     */
    private function enumClass(string $type): string|false
    {
        return enum_exists($type) && is_subclass_of($type, BackedEnum::class) ? $type : false;
    }

    /**
     * @param list<string> $types
     */
    private function objectType(array $types): bool
    {
        foreach ($types as $type) {
            if (str_starts_with($type, 'array<string, ') || str_starts_with($type, 'array<array-key, ')) {
                return true;
            }
            if (class_exists($type) || interface_exists($type)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Keys in JCS order (C2-A-217), as the AST JSON text gives them.
     *
     * @param list<string> $item
     * @param \stdClass|array<array-key, mixed> $value
     * @param class-string $owner
     *
     * @return array<string, mixed>
     */
    private function decodeMap(array $item, stdClass|array $value, string $owner): array
    {
        $entries = is_array($value) ? $value : get_object_vars($value);
        TreeEncoder::sortKeys($entries);
        $out = [];
        foreach ($entries as $key => $entry) {
            $types = $item;
            if ($item === ['MarkupCarve\\Carve\\Ast\\Value\\DataValue']) {
                $types = [$this->dataClass((string)$key, $owner)];
            }
            $out[self::utf8((string)$key)] = $this->decode($types, $entry, $owner);
        }

        return $out;
    }

    private function jsonValue(mixed $value): string
    {
        $canonical = TreeEncoder::canonical($value);
        if ($this->readsJson && str_contains($canonical, CanonicalNul::ESCAPE)) {
            $canonical = (new CanonicalNul())->replaced($canonical);
        }

        return json_encode(json_decode($canonical, false, 4096, JSON_THROW_ON_ERROR), self::JSON_FLAGS);
    }

    /**
     * @param string $key
     * @param class-string $owner
     *
     * @return class-string
     */
    private function dataClass(string $key, string $owner): string
    {
        return match ($key) {
            'carve.annotation' => CarveAnnotation::class,
            'carve.source' => CarveSource::class,
            'carve.style' => $owner === DocumentData::class ? CarveStyleRoot::class : CarveStyleNode::class,
            default => JsonValue::class,
        };
    }

    private function reflected(?ReflectionType $type): string
    {
        if ($type instanceof ReflectionNamedType) {
            return ($type->allowsNull() && $type->getName() !== 'null' ? 'null|' : '') . $type->getName();
        }
        if ($type instanceof ReflectionUnionType) {
            return implode(
                '|',
                array_map(static fn ($t): string => $t instanceof ReflectionNamedType ? $t->getName() : '', $type->getTypes()),
            );
        }

        return '';
    }

    /**
     * The top-level members of a documented union, without `null` and leading backslashes.
     *
     * @return list<string>
     */
    private function union(string $type): array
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
