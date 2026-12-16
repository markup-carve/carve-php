<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\ProseMirror;

/**
 * @internal
 */
final class ParagraphRole
{
    /**
     * @param array<string, mixed> $node
     * @param bool $inline
     *
     * @return array<string, mixed>
     */
    public static function apply(array $node, bool $inline): array
    {
        $loaded = $node['role'] ?? null;
        unset($node['role']);
        $kept = [];
        foreach (Kit::nodes($node['children'] ?? null) as $child) {
            if (($child['type'] ?? null) === 'text' && InlineEdits::plain($child) && trim(Kit::str($child['value']), " \t") === '') {
                continue;
            }
            $kept[] = $child;
        }
        $only = $kept[0] ?? [];
        $type = $only['type'] ?? null;
        if ($type !== 'image' && !($type === 'math' && ($only['display'] ?? false) === true)) {
            return $node;
        }
        if (count($kept) % 2 === 0 || ($loaded !== $type && ($inline || !self::singleLine($only)))) {
            return $node;
        }
        foreach ($kept as $at => $child) {
            if ($at > 0 && ($child['type'] ?? null) !== ($at % 2 === 1 ? 'soft_break' : 'comment')) {
                return $node;
            }
        }
        $node['children'] = $kept;

        return $node + ['role' => $type];
    }

    /**
     * @param array<string, mixed> $node
     */
    private static function singleLine(array $node): bool
    {
        if (($node['type'] ?? null) === 'math') {
            return !str_contains(Kit::str($node['value'] ?? null), "\n");
        }

        return ($node['refForm'] ?? null) !== 'shortcut' && !str_contains(Kit::str($node['alt'] ?? null), "\n");
    }
}
