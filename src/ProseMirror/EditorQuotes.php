<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\ProseMirror;

/**
 * @internal
 */
final class EditorQuotes
{
    /**
     * @param array<int, array<string, mixed>> $nodes
     */
    public static function turn(array &$nodes): void
    {
        $visible = [];
        $quotes = [];
        foreach ($nodes as $at => &$node) {
            $type = $node['type'] ?? null;
            if (($type === 'comment' && ($node['form'] ?? null) === 'braced') || ($type === 'text' && ($node['value'] ?? null) === '')) {
                continue;
            }
            if (!isset($node['$host'])) {
                if (is_array($node['children'] ?? null)) {
                    $children = Kit::nodes($node['children']);
                    self::turn($children);
                    $node['children'] = $children;
                }
                if ($type === 'smart_punctuation' && in_array($node['source'] ?? null, ["'", '"'], true)) {
                    $quotes[count($visible)] = $at;
                }
            }
            $visible[] = $at;
        }
        unset($node);
        self::orient($nodes, $visible, $quotes);
    }

    /**
     * @param array<int, array<string, mixed>> $nodes
     * @param array<int> $visible
     * @param array<int, int> $quotes
     */
    private static function orient(array &$nodes, array $visible, array $quotes): void
    {
        $opened = -2;
        foreach ($quotes as $index => $at) {
            $before = $nodes[$visible[$index - 1] ?? -1] ?? [];
            $after = $nodes[$visible[$index + 1] ?? -1] ?? [];
            $left = ($before['type'] ?? null) === 'smart_punctuation' ? '' : self::source($before);
            $break = in_array($before['type'] ?? null, ['soft_break', 'hard_break', 'non_breaking_space'], true);
            $opens = $index === 0 || $opened === $index - 1 || $break
                || preg_match('/[ \t\n\x{00a0}(\[{=:“‘]$/uD', $left);
            $single = $nodes[$at]['source'] === "'";
            [$kind, $glyph] = self::quote($single, $opens, $left, self::source($after));
            $nodes[$at]['kind'] = $kind;
            $nodes[$at]['glyph'] = $glyph;
            if ($opens && $kind !== 'apostrophe') {
                $opened = $index;
            }
        }
    }

    /**
     * @param array<string, mixed> $node
     */
    public static function source(array $node): string
    {
        return Kit::str(match ($node['type'] ?? null) {
            'text' => $node['value'] ?? null,
            'abbreviation' => $node['key'] ?? null,
            'smart_punctuation' => $node['source'] ?? null,
            default => '',
        });
    }

    /**
     * @return array{string, string}
     */
    private static function quote(bool $single, bool $opens, string $left, string $right): array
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
