<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Ast;

use Closure;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Ast\Value\SnippetDefinitionAttrs;
use MarkupCarve\Carve\Json\TreeEncoder;
use MarkupCarve\Carve\Writer\ReadonlyInput;
use function is_array;
use function is_object;
use function is_string;

/**
 * The nodes of a readonly tree by RFC 6901 path, in structural walk order. Map members are visited in canonical
 * JSON key order, so the paths and their order are those of the tree's JSON.
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 *
 * @internal
 */
final readonly class EditorTreeMap
{
    /**
     * @param array<string, \MarkupCarve\Carve\Ast\Node> $nodes
     */
    private function __construct(public array $nodes)
    {
    }

    public static function of(Node $root): self
    {
        $nodes = [];
        self::visit($root, function (Node $node, string $path) use (&$nodes): void {
            $nodes[$path] = $node;
        });

        return new self($nodes);
    }

    public function at(string $path): ?Node
    {
        return $this->nodes[$path] ?? null;
    }

    /**
     * @return list<string>
     */
    public function pathsOf(NodeType $type): array
    {
        $paths = [];
        foreach ($this->nodes as $path => $node) {
            if ($node->type() === $type) {
                $paths[] = (string)$path;
            }
        }

        return $paths;
    }

    /**
     * The node's canonical JSON without positions and host node ids: equal for nodes that differ only in those.
     */
    public static function signature(Node $node): string
    {
        $fields = (new ReadonlyInput(positions: false))->subtree($node);

        return TreeEncoder::canonical(self::withoutPlacement($fields));
    }

    public static function hasAttributes(Node $node): bool
    {
        $attrs = property_exists($node, 'attrs') ? $node->attrs : null;

        return match (true) {
            $attrs instanceof Attributes => $attrs->id !== null || ($attrs->classes ?? []) !== [] || ($attrs->keyValues ?? []) !== [],
            $attrs instanceof SnippetDefinitionAttrs => ($attrs->classes ?? []) !== [] || ($attrs->keyValues ?? []) !== [],
            default => false,
        };
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param \Closure(\MarkupCarve\Carve\Ast\Node, string): void $accept
     * @param string $path
     */
    public static function visit(Node $node, Closure $accept, string $path = ''): void
    {
        $accept($node, $path);
        foreach (NodeSlotOrder::BY_KIND[$node->type()->value] as $slot) {
            self::follow($node, explode('.', $slot), $path, $accept);
        }
    }

    /**
     * @param object|array<array-key, DecodedValue> $value
     * @param list<string> $parts
     * @param string $path
     * @param \Closure(\MarkupCarve\Carve\Ast\Node, string): void $accept
     */
    private static function follow(object|array $value, array $parts, string $path, Closure $accept): void
    {
        if ($parts === []) {
            self::nodes($value, $path, $accept);

            return;
        }
        $part = array_shift($parts);
        if ($part === '*') {
            foreach (self::members($value) as $key => $member) {
                self::follow($member, $parts, $path . '/' . self::escape((string)$key), $accept);
            }

            return;
        }
        $next = is_array($value) ? ($value[$part] ?? null) : (property_exists($value, $part) ? $value->{$part} : null);
        if (is_object($next) || is_array($next)) {
            self::follow($next, $parts, $path . '/' . self::escape($part), $accept);
        }
    }

    /**
     * @param object|array<array-key, DecodedValue> $value
     * @param string $path
     * @param \Closure(\MarkupCarve\Carve\Ast\Node, string): void $accept
     */
    private static function nodes(object|array $value, string $path, Closure $accept): void
    {
        if ($value instanceof Node) {
            self::visit($value, $accept, $path);

            return;
        }
        foreach (self::members($value) as $key => $member) {
            self::nodes($member, $path . '/' . self::escape((string)$key), $accept);
        }
    }

    /**
     * The object and array members of a list or map, maps in canonical key order.
     *
     * @param object|array<array-key, DecodedValue> $value
     *
     * @return array<array-key, object|array<array-key, DecodedValue>>
     */
    private static function members(object|array $value): array
    {
        if (is_object($value)) {
            $value = property_exists($value, 'items') && is_array($value->items) ? $value->items : get_object_vars($value);
        }
        if (!array_is_list($value)) {
            TreeEncoder::sortKeys($value);
        }

        return array_filter($value, static fn ($member): bool => is_object($member) || is_array($member));
    }

    private static function escape(string $part): string
    {
        return str_replace(['~', '/'], ['~0', '~1'], $part);
    }

    /**
     * Drops `pos` at every depth and the `id` of every node; the `attrs` and `data` of a node hold no nodes.
     *
     * @param array<array-key, DecodedValue> $value
     * @param bool $node Whether `$value` may be a node.
     *
     * @return array<array-key, DecodedValue>
     */
    private static function withoutPlacement(array $value, bool $node = true): array
    {
        unset($value['pos']);
        $isNode = $node && is_string($value['type'] ?? null);
        if ($isNode) {
            unset($value['id']);
        }
        foreach ($value as $key => $part) {
            if (is_array($part)) {
                $value[$key] = self::withoutPlacement($part, $node && !($isNode && ($key === 'attrs' || $key === 'data')));
            }
        }

        return $value;
    }
}
