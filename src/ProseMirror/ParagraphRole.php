<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\ProseMirror;

use MarkupCarve\Carve\Ast\NodeType;

/**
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
        if (count($kept) % 2 === 0 || ($loaded !== $type && ($inline || !$this->singleLine($only)))) {
            return $node;
        }
        foreach ($kept as $at => $child) {
            if ($at > 0 && ($child['type'] ?? null) !== ($at % 2 === 1 ? NodeType::SoftBreak->value : NodeType::Comment->value)) {
                return $node;
            }
        }
        $node['children'] = $kept;

        return $node + ['role' => $type];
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
