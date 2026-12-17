<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\ProseMirror;

use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\Inline\Content;

/**
 * @phpstan-import-type EditorNode from \MarkupCarve\Carve\ProseMirror\Kit
 * @phpstan-import-type EditorNodes from \MarkupCarve\Carve\ProseMirror\Kit
 * @phpstan-type InlineLeaf array{
 *     pm: EditorNode, pointer: string, marks: EditorNodes, markPointers: array<int, string>, keys: array<int, string>
 * }
 *
 * @internal
 */
trait ProseMirrorToCarveTablesAndMarks
{
    use ProseMirrorToCarveTables;

    /**
     * @return array<string>
     */
    private function ownedMarkAttributes(string $type): array
    {
        $this->marks ??= Kit::inverse(Kit::MARKS);

        return $this->marks[$type][1] ?? [];
    }

    private function isBuiltInLink(string $type): bool
    {
        return $type === NodeType::Link->value && !isset($this->mapping['marks'][$type]);
    }

    /**
     * A loaded node and its editor-owned attributes identify a mark instance.
     *
     * @param array<string, mixed> $mark
     */
    private function markKey(array $mark): string
    {
        $carve = Kit::carveOf($mark);
        $id = $carve['$id'] ?? null;
        $type = Kit::str($mark['type'] ?? null);
        $attrs = Kit::map($mark['attrs'] ?? null);
        $href = $attrs['href'] ?? $carve['href'] ?? null;
        if ($this->isBuiltInLink($type) && is_string($href)) {
            $attrs['href'] = $this->edits->destination($href, isset($carve['key']) && !isset($carve['$defined']));
        }
        if ($id !== null) {
            unset($attrs['carve']);
            $host = $this->mapping['marks'][$type] ?? null;
            if ($host !== null) {
                if ($host->attributes !== null) {
                    $attrs = $this->declaredMarkAttrs($host, $attrs);
                } else {
                    foreach ($host->ignoredAttributes as $ignored) {
                        unset($attrs[$ignored]);
                    }
                    $callbackCarve = Kit::treeFields($carve);
                    if ($callbackCarve !== []) {
                        $attrs['carve'] = $callbackCarve;
                    }
                }
            } else {
                $identity = [];
                foreach ($this->ownedMarkAttributes($type) as $name) {
                    if (isset($attrs[$name])) {
                        $identity[$name] = $attrs[$name];
                    }
                }
                $attrs = $identity;
            }
            ksort($attrs);

            return '#' . serialize([$id, $type, $attrs]);
        }

        return $type . ':' . Kit::encode($attrs);
    }

    /**
     * Rebuilds the nested inline containers from the marks of each leaf: a longer run opens outside a shorter one.
     *
     * @param array<int, EditorNode> $content
     * @param string $base
     * @param int $offset The index of `$content[0]` in the content of the node at `$base`.
     * @param bool $block
     *
     * @return array<int, EditorNode>
     */
    private function inlines(array $content, string $base, int $offset = 0, bool $block = false): array
    {
        $leaves = $this->leaves($content, $base, $offset, $block);
        $runs = array_fill(0, count($leaves), []);
        for ($index = count($leaves) - 1; $index >= 0; $index--) {
            foreach ($leaves[$index]['keys'] as $key) {
                $runs[$index][$key] = 1 + ($runs[$index + 1][$key] ?? 0);
            }
        }
        // The nodes in order of creation; a container's children are the ids under it in $kids, -1 is the root.
        $nodes = [];
        $kids = [-1 => []];
        $stack = [];
        foreach ($leaves as $index => $leaf) {
            $keep = 0;
            $open = count($stack);
            while ($keep < $open && in_array($stack[$keep]['key'], $leaf['keys'], true)) {
                $keep++;
            }
            $stack = array_slice($stack, 0, $keep);
            foreach ($this->fresh($leaf, array_column($stack, 'key'), $runs[$index], count($stack)) as $entry) {
                $id = count($nodes);
                $nodes[] = $this->tag($this->markNode($entry['mark']), $leaf['markPointers'][$entry['order']]);
                $kids[$stack === [] ? -1 : $stack[count($stack) - 1]['id']][] = $id;
                $kids[$id] = [];
                $stack[] = ['key' => $entry['key'], 'id' => $id];
            }
            $id = count($nodes);
            $host = $this->mapping['nodes'][Kit::str($leaf['pm']['type'] ?? null)] ?? null;
            $node = $host !== null ? $this->saveMapped($leaf['pm'], $host, 'inline', $leaf['pointer']) : $this->leaf($leaf['pm']);
            if (!array_key_exists('$pointer', $node)) {
                $node['$pointer'] = $leaf['pointer'];
            }
            if (isset($leaf['pm']['$feed'])) {
                $node['$feed'] = true;
            }
            $nodes[] = $node;
            $kids[$stack === [] ? -1 : $stack[count($stack) - 1]['id']][] = $id;
        }

        return $this->assemble($nodes, $kids, -1);
    }

    /**
     * Each inline node with its pointer and the marks that wrap it.
     *
     * @param array<int, EditorNode> $content
     * @param string $base
     * @param int $offset
     * @param bool $block
     *
     * @return array<InlineLeaf>
     */
    private function leaves(array $content, string $base, int $offset, bool $block): array
    {
        $leaves = [];
        foreach ($this->lines->entries($content, $this->cell, $block) as [$at, $pm]) {
            $pointer = $base . '/content/' . ($at + $offset);
            $type = $pm['type'] ?? null;
            if (is_string($type) && isset(self::NAMED[$type]) && $this->isNameless($pm)) {
                continue;
            }
            $marks = [];
            $markPointers = [];
            $keys = [];
            foreach (Kit::nodes($pm['marks'] ?? null) as $index => $mark) {
                if (!in_array($mark['type'] ?? null, ['code', 'carveTextData'], true)) {
                    $marks[] = $mark;
                    $markPointers[] = $pointer . '/marks/' . $index;
                    $keys[] = $this->markKey($mark);
                }
            }
            $leaves[] = ['pm' => $pm, 'pointer' => $pointer, 'marks' => $marks, 'markPointers' => $markPointers, 'keys' => $keys];
        }

        return $leaves;
    }

    /**
     * The marks of `$leaf` not open yet, in the order they open: the longest run first, then the loaded depth.
     *
     * @phpstan-param InlineLeaf $leaf
     *
     * @param array<string, array|string> $leaf
     * @param array<string> $opened
     * @param array<string, int> $run
     * @param int $openCount
     *
     * @return array<array{mark: EditorNode, order: int, key: string}>
     */
    private function fresh(array $leaf, array $opened, array $run, int $openCount): array
    {
        $fresh = [];
        foreach ($leaf['marks'] as $order => $mark) {
            $key = $leaf['keys'][$order];
            if (!in_array($key, $opened, true)) {
                $fresh[] = ['mark' => $mark, 'order' => $order, 'key' => $key];
            }
        }
        if (count($fresh) < 2) {
            return $fresh;
        }
        $used = [];
        foreach ($fresh as $entry) {
            $depth = Kit::carveOf($entry['mark'])['$depth'] ?? null;
            if (is_int($depth)) {
                $used[$depth] = true;
            }
        }
        $next = $openCount;
        foreach ($fresh as &$entry) {
            $depth = Kit::carveOf($entry['mark'])['$depth'] ?? null;
            if (is_int($depth)) {
                $entry['depth'] = $depth;
            } elseif (isset($this->mapping['marks'][Kit::str($entry['mark']['type'] ?? null)])) {
                while (isset($used[$next])) {
                    $next++;
                }
                $entry['depth'] = $next;
                $used[$next++] = true;
            } else {
                $entry['depth'] = INF;
            }
        }
        unset($entry);
        usort($fresh, static fn (array $a, array $b): int => [$run[$b['key']], $a['depth'], $a['order']]
            <=> [$run[$a['key']], $b['depth'], $b['order']]);

        return $fresh;
    }

    /**
     * @param array<int, EditorNode> $nodes
     * @param array<int, array<int>> $kids
     * @param int $parent
     *
     * @return array<int, EditorNode>
     */
    private function assemble(array $nodes, array $kids, int $parent): array
    {
        $out = [];
        foreach ($kids[$parent] as $id) {
            $node = $nodes[$id];
            if (isset($kids[$id])) {
                $node['children'] = $this->assemble($nodes, $kids, $id);
            }
            $out[] = $node;
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $mark
     *
     * @throws \MarkupCarve\Carve\CarveOptionError
     *
     * @return array<string, mixed>
     */
    private function markNode(array $mark): array
    {
        $this->marks ??= Kit::inverse(Kit::MARKS);
        $type = Kit::str($mark['type'] ?? null);
        $host = $this->mapping['marks'][$type] ?? null;
        if ($host !== null) {
            return $this->saveMappedMark($mark, $host);
        }
        $spec = $this->marks[$type] ?? null;
        if ($spec === null) {
            throw new CarveOptionError('doc', sprintf('ProseMirrorToCarve: no Carve node for the ProseMirror mark "%s"', $type));
        }
        [$tree, $owned] = $spec;
        $node = $this->with(['type' => $tree], Kit::treeFields(Kit::carveOf($mark)));
        $attrs = Kit::map($mark['attrs'] ?? null);
        foreach ($owned as $key) {
            if (isset($attrs[$key])) {
                $node[$key] = $attrs[$key];
            }
        }
        if ((Kit::carveOf($mark)['$defined'] ?? false) === true) {
            $node['$defined'] = true;
        }
        $node['children'] = [];

        return $node;
    }

    /**
     * @param array<string, mixed> $mark
     * @param \MarkupCarve\Carve\ProseMirror\MappingEntry $entry
     *
     * @throws \MarkupCarve\Carve\CarveOptionError
     *
     * @return array<string, mixed>
     */
    private function saveMappedMark(array $mark, MappingEntry $entry): array
    {
        if ($entry->as !== null) {
            return ['type' => 'span', 'attrs' => Kit::mappedAttrs($entry, Kit::map($mark['attrs'] ?? null)), 'children' => []];
        }
        $toTree = $entry->toTree;
        if ($toTree === null) {
            throw new CarveOptionError('mapping', sprintf(
                'ProseMirrorToCarve: the mapping of the ProseMirror mark "%s" has no toTree',
                Kit::str($mark['type'] ?? null),
            ));
        }

        $node = $toTree($mark);
        if (!$node instanceof InlineContent || !is_array(get_object_vars($node)['children'] ?? null)) {
            throw new CarveOptionError(
                'mapping',
                sprintf(
                    'toTree for mark "%s" must return a typed inline container node, not an array or leaf',
                    Kit::str($mark['type'] ?? null),
                ),
            );
        }

        return array_merge($this->json->node($node), ['children' => [], '$wrapper' => true]);
    }

    /**
     * @param array<string, mixed> $pm
     *
     * @throws \MarkupCarve\Carve\CarveOptionError
     *
     * @return array<string, mixed>
     */
    private function leaf(array $pm): array
    {
        $carve = Kit::carveOf($pm);
        $attrs = Kit::map($pm['attrs'] ?? null);
        $type = Kit::str($pm['type'] ?? null);

        return match ($type) {
            'text' => $this->text($pm),
            'hardBreak' => $this->with(['type' => 'hard_break'], Kit::treeFields($carve)),
            'carveSoftBreak' => $this->with(['type' => 'soft_break'], Kit::treeFields($carve)),
            'image' => $this->image($pm, $this->captionedLine),
            'carveMath' => $this->with(['type' => 'math'], Kit::treeFields($carve))
                + ['display' => ($attrs['display'] ?? null) === true, 'value' => Kit::str($attrs['value'] ?? null)],
            'carveFootnoteRef' => $this->with(['type' => 'footnote_ref'], Kit::treeFields($carve))
                + ['key' => Kit::str($attrs['key'] ?? null), 'namespace' => 'footnote'],
            'carveInline' => $this->atom($pm, $carve),
            default => $this->legacyLeaf($pm, $type, $attrs) ?? throw new CarveOptionError(
                'doc',
                sprintf('ProseMirrorToCarve: no Carve node for the ProseMirror inline "%s"', $type),
            ),
        };
    }

    /**
     * @param array<string, mixed> $pm
     * @param array<string, mixed> $carve
     *
     * @return array<string, mixed>
     */
    private function atom(array $pm, array $carve): array
    {
        if (
            ($carve['type'] ?? null) === 'smart_punctuation' && is_string($carve['source'] ?? null)
            && in_array('code', array_column(Kit::nodes($pm['marks'] ?? null), 'type'), true)
        ) {
            return ['type' => 'code', 'value' => $carve['source']];
        }

        return Kit::map(Kit::clean($carve));
    }

    /**
     * The inline nodes the 0.1 bridge read that the 0.2 kit does not write; null for any other name.
     *
     * @param array<string, mixed> $pm
     * @param string $type
     * @param array<string, mixed> $attrs
     *
     * @return array<string, mixed>|null
     */
    private function legacyLeaf(array $pm, string $type, array $attrs): ?array
    {
        if (isset(self::NAMED[$type])) {
            return $this->named->named($attrs, ...self::NAMED[$type]);
        }

        return match ($type) {
            'carveLiteral' => ['type' => 'literal_inline', 'value' => $this->legacyText($pm, $attrs)],
            'carveCommentInline' => [
                'type' => 'comment',
                'form' => ($attrs['delimited'] ?? null) === true ? 'braced' : 'line',
                'value' => $this->legacyText($pm, $attrs),
            ],
            default => null,
        };
    }

    /**
     * A named atom with neither an id nor a label has nothing to write (0.1 left it out too).
     *
     * @param array<string, mixed> $pm
     */
    private function isNameless(array $pm): bool
    {
        $type = Kit::str($pm['type'] ?? null);
        if (isset($this->mapping['nodes'][$type])) {
            return false;
        }
        $attrs = Kit::map($pm['attrs'] ?? null);
        $sigil = self::NAMED[$type][0];

        return $this->named->nameOf($attrs['id'] ?? null, $sigil) === '' && $this->named->nameOf($attrs['label'] ?? null, $sigil) === '';
    }

    /**
     * The text of a 0.1 literal or inline comment: its child text, or the legacy `content` attribute.
     *
     * @param array<string, mixed> $pm
     * @param array<string, mixed> $attrs
     */
    private function legacyText(array $pm, array $attrs): string
    {
        return $this->content($pm) !== [] ? $this->textOf($pm) : Kit::str($attrs['content'] ?? null);
    }

    /**
     * @param array<string, mixed> $pm
     *
     * @return array<string, mixed>
     */
    private function text(array $pm): array
    {
        $metadata = [];
        foreach (Kit::nodes($pm['marks'] ?? null) as $mark) {
            if (($mark['type'] ?? null) === 'carveTextData') {
                $metadata = Kit::treeFields(Kit::carveOf($mark));
            }
            if (($mark['type'] ?? null) === 'code') {
                return $this->with(['type' => 'code'], Kit::treeFields(Kit::carveOf($mark))) + ['value' => Kit::str($pm['text'] ?? null)];
            }
        }

        return ['type' => 'text', 'value' => Kit::str($pm['text'] ?? null)] + $metadata;
    }

    /**
     * @param array<string, mixed> $pm
     * @param bool $captioned
     *
     * @return array<string, mixed>
     */
    private function image(array $pm, bool $captioned): array
    {
        $attrs = Kit::map($pm['attrs'] ?? null);
        $node = $this->with(['type' => 'image'], Kit::treeFields(Kit::carveOf($pm)));
        if ((Kit::carveOf($pm)['$defined'] ?? false) === true) {
            $node['$defined'] = true;
        }
        foreach (['src' => 'src', 'alt' => 'alt', 'title' => 'tooltip'] as $attr => $key) {
            if (is_string($attrs[$attr] ?? null)) {
                $node[$key] = $attrs[$attr];
            }
        }
        $alt = $node['alt'] ?? null;
        $single = $captioned || $this->cell;
        if (is_string($alt) && str_contains($alt, "\n") && ($single || (Kit::carveOf($pm)['$originalAlt'] ?? null) !== $alt)) {
            $node['alt'] = $this->altLines($alt, $single);
        }
        // An editor image with no alt text is what `![](src)` parses to; the schema wants `alt` unless decorative.
        if (!isset($node['alt']) && ($node['decorative'] ?? null) !== true) {
            $node['alt'] = '';
        }

        return $node;
    }

    private function altLines(string $alt, bool $singleLine): string
    {
        $lines = explode("\n", $alt);
        $last = count($lines) - 1;
        foreach ($lines as $index => $line) {
            if ($index > 0) {
                $line = ltrim($line, " \t");
            }
            $lines[$index] = $index === $last ? $line : Content::trimEnd($line);
            if (!$singleLine && $index > 0 && $index < $last && $lines[$index] === '') {
                unset($lines[$index]);
            }
        }

        return implode($singleLine ? ' ' : "\n", $lines);
    }
}
