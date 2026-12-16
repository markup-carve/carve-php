<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\ProseMirror;

/**
 * @internal
 */
final class EditorComments
{
    /**
     * @param array<string, mixed> $node
     * @param mixed $before
     */
    public static function followsList(array $node, mixed $before): bool
    {
        return self::line($node) && in_array($before, ['list', 'definition_list'], true);
    }

    /**
     * @param array<int, array<string, mixed>> $nodes
     *
     * @return array<int, array<string, mixed>>
     */
    public static function free(array $nodes): array
    {
        $before = null;
        foreach ($nodes as &$node) {
            if (!isset($node['$whole']) && !isset($node['$host']) && self::followsList($node, $before)) {
                $node['form'] = 'block';
            }
            $before = $node['type'] ?? null;
        }

        return $nodes;
    }

    /**
     * @param array<string, mixed> $node
     */
    public static function line(array $node): bool
    {
        return ($node['type'] ?? null) === 'comment' && ($node['form'] ?? null) === 'line';
    }

    /**
     * @param array<string, mixed> $node
     */
    public static function brace(array &$node): void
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
    public static function codeLike(array $pm, string $type, string $value): array
    {
        $carve = Kit::carveOf($pm);
        $node = ['type' => $type] + Kit::treeFields($carve, $type);
        if ($type !== 'comment') {
            if ($value !== '' && !str_ends_with($value, "\n") && ($carve['$newline'] ?? null) !== false) {
                $value .= "\n";
            }
        } elseif (($carve['$loose'] ?? false) === true) {
            $node['$whole'] = true;
        } elseif (str_contains($value, "\n")) {
            $node['form'] = 'block';
        } elseif (self::line($node)) {
            $value = rtrim($value, " \t");
            if (($carve['$placed'] ?? false) === true) {
                $node['$whole'] = true;
            }
        }
        $node['value'] = $value;

        return $node;
    }
}
