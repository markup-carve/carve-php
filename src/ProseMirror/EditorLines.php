<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\ProseMirror;

/**
 * @internal
 */
final class EditorLines
{
    /**
     * @param array<int, array<string, mixed>> $content
     * @param bool $cell
     * @param bool $block
     *
     * @return array<int, array{int, array<string, mixed>}>
     */
    public static function entries(array $content, bool $cell, bool $block): array
    {
        $entries = [];
        foreach ($content as $at => $pm) {
            $text = Kit::str($pm['text'] ?? null);
            if (($pm['type'] ?? null) !== 'text' || !str_contains($text, "\n") || self::literal($pm, $cell)) {
                $entries[] = [$at, $pm];

                continue;
            }
            $parts = preg_split('/[ \t]*\n[ \t\n]*/', $text);
            foreach ($parts ?: [] as $i => $part) {
                if ($i > 0) {
                    $entries[] = [$at, ['type' => 'carveSoftBreak', 'marks' => $pm['marks'] ?? [], '$feed' => true]];
                }
                if ($part !== '') {
                    $entries[] = [$at, ['text' => $part] + $pm];
                }
            }
        }

        return self::trim($entries, $block);
    }

    /**
     * @param array<string, mixed> $pm
     * @param bool $cell
     */
    private static function literal(array $pm, bool $cell): bool
    {
        $marks = Kit::nodes($pm['marks'] ?? null);

        return ($cell && $marks === []) || in_array('code', array_column($marks, 'type'), true);
    }

    /**
     * @param array<int, array{int, array<string, mixed>}> $entries
     * @param bool $block
     *
     * @return array<int, array{int, array<string, mixed>}>
     */
    private static function trim(array $entries, bool $block): array
    {
        $end = count($entries);
        while ($end > 0 && isset($entries[$end - 1][1]['$feed'])) {
            $end--;
        }
        $out = [];
        $last = null;
        for ($i = 0; $i < $end; $i++) {
            $entry = $entries[$i];
            $pm = $entry[1];
            if (isset($pm['$feed']) && ($last === null || $last === 'carveSoftBreak')) {
                continue;
            }
            $last = $pm['type'] ?? '';
            if ($block && $out === [] && self::bare($pm)) {
                continue;
            }
            $out[] = $entry;
        }
        while ($out !== []) {
            $pm = $out[count($out) - 1][1];
            if (!$block || !self::bare($pm)) {
                break;
            }
            array_pop($out);
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $pm
     */
    private static function bare(array $pm): bool
    {
        return ($pm['type'] ?? null) === 'carveSoftBreak' && empty($pm['marks']);
    }

    /**
     * @param array<int, array<string, mixed>> $nodes
     *
     * @return array<int, array<string, mixed>>
     */
    public static function spaced(array $nodes): array
    {
        foreach ($nodes as &$node) {
            if (isset($node['$feed'])) {
                $node = ['type' => 'text', 'value' => ' '] + array_intersect_key($node, ['$pointer' => true]);
            } elseif (!isset($node['$host']) && is_array($node['children'] ?? null)) {
                $node['children'] = self::spaced(Kit::nodes($node['children']));
            }
        }

        return $nodes;
    }

    /**
     * @param array<int, array<string, mixed>> $lines
     *
     * @return array<int, array<string, mixed>>
     */
    public static function split(array $lines): array
    {
        $out = [];
        foreach ($lines as $line) {
            if (($line['type'] ?? null) !== 'line' || isset($line['$host'])) {
                $out[] = $line;

                continue;
            }
            $nodes = Kit::nodes($line['children'] ?? null);
            $current = [];
            foreach (self::pieces($nodes, !isset($line['$whole']), true) as [$break, $node]) {
                if (!$break) {
                    $current[] = $node;

                    continue;
                }
                $last = $current[count($current) - 1] ?? [];
                if (($node['type'] ?? null) === 'hard_break' && preg_match('/[ \t]$/D', Kit::str($last['value'] ?? null))) {
                    $current[] = $node;
                }
                $line['children'] = $current;
                $out[] = $line;
                $line = ['type' => 'line', '$pointer' => $line['$pointer'] ?? null];
                $current = [];
            }
            $line['children'] = $current;
            $out[] = $line;
        }

        return $out;
    }

    /**
     * @param array<int, array<string, mixed>> $nodes
     * @param bool $hard
     * @param bool $root
     *
     * @return iterable<array{bool, array<string, mixed>}>
     */
    private static function pieces(array $nodes, bool $hard, bool $root): iterable
    {
        foreach ($nodes as $at => $node) {
            $type = $node['type'] ?? null;
            $break = $hard && $type === 'hard_break' && (!$root || $at < count($nodes) - 1);
            if ($type === 'inline_footnote' || isset($node['$host']) || empty($node['children'])) {
                yield [!isset($node['$host']) && ($break || isset($node['$feed'])), $node];

                continue;
            }
            $children = Kit::nodes($node['children']);
            $node['children'] = [];
            foreach (self::pieces($children, $hard, false) as [$split, $child]) {
                if (!$split) {
                    $node['children'][] = $child;

                    continue;
                }
                if ($node['children'] !== []) {
                    yield [false, $node];

                    self::removeId($node);
                    $node['children'] = [];
                }

                yield [true, $child];
            }
            if ($node['children'] !== []) {
                yield [false, $node];
            }
        }
    }

    /**
     * @param array<string, mixed> $node
     */
    private static function removeId(array &$node): void
    {
        unset($node['id']);
        $attrs = Kit::map($node['attrs'] ?? null);
        if (!isset($attrs['id'])) {
            return;
        }
        unset($attrs['id'], $node['attrs']);
        if ($attrs !== []) {
            $node['attrs'] = $attrs;
        }
    }
}
