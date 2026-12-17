<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\ProseMirror;

use MarkupCarve\Carve\Ast\NodeType;

/**
 * @phpstan-import-type EditorNode from \MarkupCarve\Carve\ProseMirror\Kit
 *
 * @internal
 */
final class EditorComments
{
    /**
     * @param array<string, mixed> $node
     * @param string|null $before
     */
    public function followsList(array $node, ?string $before): bool
    {
        return $this->line($node) && in_array($before, [NodeType::ListNode->value, NodeType::DefinitionList->value], true);
    }

    /**
     * @param array<int, EditorNode> $nodes
     *
     * @return array<int, EditorNode>
     */
    public function free(array $nodes): array
    {
        $before = null;
        foreach ($nodes as &$node) {
            if (!isset($node['$whole']) && !isset($node['$host']) && $this->followsList($node, $before)) {
                $node['form'] = 'block';
            }
            $before = is_string($node['type'] ?? null) ? $node['type'] : null;
        }

        return $nodes;
    }

    /**
     * @param array<string, mixed> $node
     */
    public function line(array $node): bool
    {
        return ($node['type'] ?? null) === NodeType::Comment->value && ($node['form'] ?? null) === 'line';
    }

    /**
     * @param array<string, mixed> $node
     */
    public function brace(array &$node): void
    {
        $node['form'] = 'braced';
        $node['value'] = str_replace('%}', '% }', Kit::str($node['value'] ?? null));
    }

    /**
     * @param array<string, mixed> $pm
     * @param string $type
     * @param string $value
     *
     * @return array<string, mixed>
     */
    public function codeLike(array $pm, string $type, string $value): array
    {
        $carve = Kit::carveOf($pm);
        $node = ['type' => $type] + Kit::treeFields($carve, $type);
        if ($type !== NodeType::Comment->value) {
            if ($value !== '' && !str_ends_with($value, "\n") && ($carve['$newline'] ?? null) !== false) {
                $value .= "\n";
            }
        } elseif (($carve['$loose'] ?? false) === true) {
            $node['$whole'] = true;
        } elseif (str_contains($value, "\n")) {
            $node['form'] = 'block';
        } else {
            $node += ['form' => 'line'];
            if ($this->line($node)) {
                $value = rtrim($value, " \t");
                if (($carve['$placed'] ?? false) === true) {
                    $node['$whole'] = true;
                }
            }
        }
        $node['value'] = $value;

        return $node;
    }
}
