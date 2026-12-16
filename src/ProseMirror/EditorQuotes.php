<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\ProseMirror;

use MarkupCarve\Carve\Ast\NodeType;

/**
 * @phpstan-import-type EditorNode from \MarkupCarve\Carve\ProseMirror\Kit
 *
 * @internal
 */
final class EditorQuotes
{
    /**
     * @var list<string>
     */
    private const BREAKS = [NodeType::SoftBreak->value, NodeType::HardBreak->value, NodeType::NonBreakingSpace->value];

    /**
     * @param array<int, EditorNode> $nodes
     */
    public function turn(array &$nodes): void
    {
        $visible = [];
        $quotes = [];
        foreach ($nodes as $at => &$node) {
            $type = $node['type'] ?? null;
            if (
                ($type === NodeType::Comment->value && ($node['form'] ?? null) === 'braced')
                || ($type === NodeType::Text->value && ($node['value'] ?? null) === '')
            ) {
                continue;
            }
            if (!isset($node['$host'])) {
                if (is_array($node['children'] ?? null)) {
                    $children = Kit::nodes($node['children']);
                    $this->turn($children);
                    $node['children'] = $children;
                }
                if ($type === NodeType::SmartPunctuation->value && in_array($node['source'] ?? null, ["'", '"'], true)) {
                    $quotes[count($visible)] = $at;
                }
            }
            $visible[] = $at;
        }
        unset($node);
        $this->orient($nodes, $visible, $quotes);
    }

    /**
     * @param array<int, EditorNode> $nodes
     * @param array<int> $visible
     * @param array<int, int> $quotes
     */
    private function orient(array &$nodes, array $visible, array $quotes): void
    {
        $opened = -2;
        foreach ($quotes as $index => $at) {
            $before = $nodes[$visible[$index - 1] ?? -1] ?? [];
            $after = $nodes[$visible[$index + 1] ?? -1] ?? [];
            $left = ($before['type'] ?? null) === NodeType::SmartPunctuation->value ? '' : $this->source($before);
            $break = in_array($before['type'] ?? null, self::BREAKS, true);
            $opens = $index === 0 || $opened === $index - 1 || $break
                || preg_match('/[ \t\n\x{00a0}(\[{=:“‘]$/uD', $left);
            $single = $nodes[$at]['source'] === "'";
            [$kind, $glyph] = $this->quote($single, $opens, $left, $this->source($after));
            $nodes[$at]['kind'] = $kind;
            $nodes[$at]['glyph'] = $glyph;
            if ($opens && $kind !== 'apostrophe') {
                $opened = $index;
            }
        }
    }

    /**
     * @phpstan-param EditorNode $node
     *
     * @param array<string, array|bool|float|int|string|null|object> $node
     */
    public function source(array $node): string
    {
        return Kit::str(match ($node['type'] ?? null) {
            NodeType::Text->value => $node['value'] ?? null,
            NodeType::Abbreviation->value => $node['key'] ?? null,
            NodeType::SmartPunctuation->value => $node['source'] ?? null,
            default => '',
        });
    }

    /**
     * @return array{string, string}
     */
    private function quote(bool $single, bool $opens, string $left, string $right): array
    {
        if (!$single) {
            return $opens ? ['left_double_quote', '“'] : ['right_double_quote', '”'];
        }
        $inside = !$opens && preg_match('/[\p{L}\p{N}]$/uD', $left) && preg_match('/^[\p{L}\p{N}]/u', $right);
        if ($inside || preg_match('/^[0-9]/', $right)) {
            return ['apostrophe', '’'];
        }

        return $opens ? ['left_single_quote', '‘'] : ['right_single_quote', '’'];
    }
}
