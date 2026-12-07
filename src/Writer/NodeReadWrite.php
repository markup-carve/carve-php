<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Value\Position;
use MarkupCarve\Carve\Json\TreeEncoder;

/**
 * Field reads of `NodeRead` for the writer's orchestration and repair.
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 *
 * @internal
 */
trait NodeReadWrite
{
    /**
     * The fields that hold a node or a list, by name in the order the decoded form keys them: declared fields first,
     * `children` last. Scalars and value objects are left out.
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue> $node
     *
     * @return array<string, \MarkupCarve\Carve\Ast\Node|array<DecodedValue>>
     */
    public function fieldValues(Node|array $node): array
    {
        $out = [];
        foreach ($node instanceof Node ? (array)$node : $node as $name => $value) {
            if (is_string($name) && ($value instanceof Node || is_array($value))) {
                $out[$name] = $value;
            }
        }
        if ($node instanceof Node && isset($out['children'])) {
            $children = $out['children'];
            unset($out['children']);
            $out['children'] = $children;
        }

        return $out;
    }

    /**
     * One step of a path: the field `$part` of a node, or the entry `$part` of a list. Null where it holds no node or
     * list.
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue> $value
     * @param string $part
     *
     * @return \MarkupCarve\Carve\Ast\Node|array<DecodedValue>|null
     */
    public function step(Node|array $value, string $part): Node|array|null
    {
        $next = $value instanceof Node ? (property_exists($value, $part) ? $value->{$part} : null) : $value[$part] ?? null;

        return $next instanceof Node || is_array($next) ? $next : null;
    }

    /**
     * The start and end offset of a node's position: a readonly `Position`, or the read-back form
     * `startOffset << 32 | endOffset` (`TreeEncoder::offsets()`).
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue>|null $node
     *
     * @return array{int, int}|null
     */
    public function offsets(Node|array|null $node): ?array
    {
        if (is_array($node)) {
            return TreeEncoder::offsets($node['pos'] ?? null);
        }
        $pos = $node !== null && property_exists($node, 'pos') ? $node->pos : null;

        return $pos instanceof Position ? [$pos->startOffset, $pos->endOffset] : null;
    }
}
