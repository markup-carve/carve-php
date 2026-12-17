<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\ProseMirror;

use MarkupCarve\Carve\Ast\NodeType;

/**
 * @phpstan-import-type EditorNode from \MarkupCarve\Carve\ProseMirror\Kit
 *
 * @internal
 */
final class ParagraphRole
{
    public function __construct(private InlineEdits $edits)
    {
    }

    /**
     * @param array<string, mixed> $node
     * @param bool $inline
     *
     * @return array<string, mixed>
     */
    public function apply(array $node, bool $inline): array
    {
        $loaded = $node['role'] ?? null;
        unset($node['role']);
        $kept = [];
        foreach (Kit::nodes($node['children'] ?? null) as $child) {
            if (
                ($child['type'] ?? null) === NodeType::Text->value && $this->edits->plain($child)
                && trim(Kit::str($child['value']), " \t") === ''
            ) {
                continue;
            }
            $kept[] = $child;
        }
        $only = $kept[0] ?? [];
        $type = $only['type'] ?? null;
        if ($type !== NodeType::Image->value && !($type === NodeType::Math->value && ($only['display'] ?? false) === true)) {
            return $node;
        }
        $held = $loaded === $type;
        if (!$this->commentLines(array_slice($kept, 1), $held) || (!$held && ($inline || !$this->singleLine($only)))) {
            return $node;
        }
        $node['children'] = $kept;

        return $node + ['role' => $type];
    }

    /**
     * Whether `$nodes` are only comment lines, each behind a soft break. A loaded role stays beside a comment of any form.
     *
     * @param array<int, EditorNode> $nodes
     * @param bool $loaded
     */
    private function commentLines(array $nodes, bool $loaded): bool
    {
        foreach (array_chunk($nodes, 2) as $pair) {
            $comment = $pair[1] ?? [];
            if (
                ($pair[0]['type'] ?? null) !== NodeType::SoftBreak->value
                || ($comment['type'] ?? null) !== NodeType::Comment->value || (!$loaded && ($comment['form'] ?? null) !== 'line')
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, mixed> $node
     */
    private function singleLine(array $node): bool
    {
        if (($node['type'] ?? null) === NodeType::Math->value) {
            return !str_contains(Kit::str($node['value'] ?? null), "\n");
        }

        return ($node['refForm'] ?? null) !== 'shortcut' && !str_contains(Kit::str($node['alt'] ?? null), "\n");
    }
}
