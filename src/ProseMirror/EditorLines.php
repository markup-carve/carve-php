<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\ProseMirror;

use MarkupCarve\Carve\Ast\NodeType;

/**
 * @phpstan-import-type EditorNode from \MarkupCarve\Carve\ProseMirror\Kit
 *
 * @internal
 */
final class EditorLines
{
    /**
     * @param array<int, EditorNode> $content
     * @param bool $cell
     * @param bool $block
     *
     * @return array<int, array{int, EditorNode}>
     */
    public function entries(array $content, bool $cell, bool $block): array
    {
        $entries = [];
        foreach ($content as $at => $pm) {
            if (($pm['type'] ?? null) === NodeType::Text->value && ($pm['text'] ?? null) === '') {
                continue;
            }
            $text = Kit::str($pm['text'] ?? null);
            if (($pm['type'] ?? null) !== 'text' || !str_contains($text, "\n") || $this->literal($pm, $cell)) {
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

        return $this->trim($entries, $block);
    }

    /**
     * @phpstan-param EditorNode $pm
     *
     * @param array<string, array|bool|float|int|string|null|object> $pm
     * @param bool $cell
     */
    private function literal(array $pm, bool $cell): bool
    {
        $marks = Kit::nodes($pm['marks'] ?? null);

        return ($cell && $marks === []) || in_array('code', array_column($marks, 'type'), true);
    }

    /**
     * @param array<int, array{int, EditorNode}> $entries
     * @param bool $block
     *
     * @return array<int, array{int, EditorNode}>
     */
    private function trim(array $entries, bool $block): array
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
            if ($block && $out === [] && $this->bare($pm)) {
                continue;
            }
            $out[] = $entry;
        }
        while ($out !== []) {
            $pm = $out[count($out) - 1][1];
            if (!$block || !$this->bare($pm)) {
                break;
            }
            array_pop($out);
        }

        return $out;
    }

    /**
     * @phpstan-param EditorNode $pm
     *
     * @param array<string, array|bool|float|int|string|null|object> $pm
     */
    private function bare(array $pm): bool
    {
        return ($pm['type'] ?? null) === 'carveSoftBreak' && empty($pm['marks']);
    }

    /**
     * @param array<int, EditorNode> $nodes
     *
     * @return array<int, EditorNode>
     */
    public function spaced(array $nodes): array
    {
        foreach ($nodes as &$node) {
            if (isset($node['$feed'])) {
                $node = ['type' => 'text', 'value' => ' '] + array_intersect_key($node, ['$pointer' => true]);
            } elseif (!isset($node['$host']) && is_array($node['children'] ?? null)) {
                $node['children'] = $this->spaced(Kit::nodes($node['children']));
            }
        }

        return $nodes;
    }

    /**
     * @param array<int, EditorNode> $lines
     *
     * @return array<int, EditorNode>
     */
    public function split(array $lines): array
    {
        $out = [];
        foreach ($lines as $line) {
            if (($line['type'] ?? null) !== NodeType::Line->value || isset($line['$host'])) {
                $out[] = $line;

                continue;
            }
            $nodes = Kit::nodes($line['children'] ?? null);
            $current = [];
            foreach ($this->pieces($nodes, !isset($line['$whole']), true) as [$break, $node]) {
                if (!$break) {
                    $current[] = $node;

                    continue;
                }
                $last = $current[count($current) - 1] ?? [];
                if (($node['type'] ?? null) === NodeType::HardBreak->value && preg_match('/[ \t]$/D', Kit::str($last['value'] ?? null))) {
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
     * @param array<int, EditorNode> $nodes
     * @param bool $hard
     * @param bool $root
     *
     * @return iterable<array{bool, EditorNode}>
     */
    private function pieces(array $nodes, bool $hard, bool $root): iterable
    {
        foreach ($nodes as $at => $node) {
            $type = $node['type'] ?? null;
            $break = $hard && $type === NodeType::HardBreak->value && (!$root || $at < count($nodes) - 1);
            if ($type === NodeType::InlineFootnote->value || isset($node['$host']) || empty($node['children'])) {
                yield [!isset($node['$host']) && ($break || isset($node['$feed'])), $node];

                continue;
            }
            $children = Kit::nodes($node['children']);
            $node['children'] = [];
            foreach ($this->pieces($children, $hard, false) as [$split, $child]) {
                if (!$split) {
                    $node['children'][] = $child;

                    continue;
                }
                if ($node['children'] !== []) {
                    yield [false, $node];

                    $this->removeId($node);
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
     * @phpstan-param EditorNode $node
     *
     * @param array<string, array|bool|float|int|string|null|object> $node
     */
    private function removeId(array &$node): void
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
