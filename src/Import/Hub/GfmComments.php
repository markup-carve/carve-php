<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

/**
 * carve#7096: a GFM HTML comment block imports as a Carve comment, as the 0.1 importer wrote it, so it stays invisible.
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 *
 * @internal
 */
final class GfmComments
{
    /**
     * @var string
     */
    private const COMMENT = '/^[ \t]*<!--[ \t]*([\s\S]*?)[ \t]*-->[ \t]*(?:\r?\n|\r)?$/';

    /**
     * The comment a raw block holds alone, or a block placeholder in a tight item's paragraph; null for any other node.
     *
     * @param array<DecodedValue> $node
     * @param array{format: string, value: string}|null $kept The raw block the node's placeholder stands for.
     *
     * @return array{type: string, form: string, value: string}|null
     */
    public function native(array $node, ?array $kept): ?array
    {
        $type = $node['type'] ?? null;
        if ($type !== 'raw_block' && ($type !== 'raw_inline' || $kept === null)) {
            return null;
        }
        $value = $kept['value'] ?? $node['value'] ?? null;
        if (!is_string($value) || preg_match(self::COMMENT, $value, $m) !== 1) {
            return null;
        }
        if (str_contains($m[1], '<!--') || str_contains($m[1], '-->')) {
            return null;
        }

        return ['type' => 'comment', 'form' => str_contains($m[1], "\n") ? 'block' : 'line', 'value' => trim($m[1])];
    }

    /**
     * A comment after a soft break occupies its own line in the native tree; one that interrupts a tight item's
     * paragraph stays in it.
     *
     * carve#7548: a line comment opening an item with siblings takes its own line above the item's paragraph.
     *
     * @param array<DecodedValue> $nodes
     * @param bool $inItem
     * @param bool $leadingItem
     *
     * @return array<DecodedValue>
     */
    public function splitLines(array $nodes, bool $inItem = false, bool $leadingItem = false): array
    {
        $itemNode = static fn ($node): bool => is_array($node) && ($node['type'] ?? null) === 'list_item';
        $siblingItems = count(array_filter($nodes, $itemNode)) > 1;
        $out = [];
        foreach (array_values($nodes) as $at => $node) {
            if (!is_array($node)) {
                $out[] = $node;

                continue;
            }
            if (is_array($node['children'] ?? null)) {
                $isItem = ($node['type'] ?? null) === 'list_item';
                $node['children'] = $this->splitLines($node['children'], $isItem, $isItem && $siblingItems);
            }
            $leading = $leadingItem && $at === 0 ? $this->leadingComment($node) : null;
            if ($leading !== null) {
                array_push($out, ...$leading);

                continue;
            }
            $split = $inItem ? null : $this->trailingComment($node);
            if ($split === null) {
                $out[] = $node;

                continue;
            }
            [$node['children'], $comment] = $split;
            $out[] = $node;
            $out[] = ['form' => 'line'] + $comment;
        }

        return $out;
    }

    /**
     * A comment following a list belongs to its last item, also within a quote or a list item.
     *
     * @param array<DecodedValue> $nodes
     *
     * @return array<DecodedValue>
     */
    public function attachToLists(array $nodes): array
    {
        $out = [];
        $list = null;
        foreach ($nodes as $node) {
            if (is_array($node) && is_array($node['children'] ?? null)) {
                $node['children'] = $this->attachToLists($node['children']);
            }
            if ($list !== null && is_array($node) && ($node['type'] ?? null) === 'comment') {
                $attached = $this->intoLastItem($list, $node);
                if ($attached !== null) {
                    $list = $attached;

                    continue;
                }
            }
            if ($list !== null) {
                $out[] = $list;
            }
            $list = is_array($node) && ($node['type'] ?? null) === 'list' ? $node : null;
            if ($list === null) {
                $out[] = $node;
            }
        }
        if ($list !== null) {
            $out[] = $list;
        }

        return $out;
    }

    /**
     * C2-B-138: a line comment below an item that ends with a list is read into the last item of that list.
     *
     * @param array<DecodedValue> $list
     * @param array<DecodedValue> $comment
     *
     * @return array<DecodedValue>|null
     */
    private function intoLastItem(array $list, array $comment): ?array
    {
        $items = $list['children'] ?? null;
        $last = is_array($items) ? array_key_last($items) : null;
        if ($last === null || !is_array($items[$last]) || !is_array($items[$last]['children'] ?? null)) {
            return null;
        }
        $children = $items[$last]['children'];
        $end = array_key_last($children);
        $inner = $end === null ? null : $children[$end];
        $attached = ($comment['form'] ?? null) === 'line' && is_array($inner) && ($inner['type'] ?? null) === 'list'
            ? $this->intoLastItem($inner, $comment)
            : null;
        if ($attached === null) {
            $children[] = $comment;
        } else {
            $children[$end] = $attached;
        }
        $items[$last]['children'] = $children;
        $list['children'] = $items;

        return $list;
    }

    /**
     * A paragraph's opening line comments and the paragraph without them, or the comments alone when nothing follows.
     *
     * @param array<DecodedValue> $node
     *
     * @return array<array<DecodedValue>>|null
     */
    private function leadingComment(array $node): ?array
    {
        if (($node['type'] ?? null) !== 'paragraph' || !is_array($node['children'] ?? null)) {
            return null;
        }
        $children = array_values($node['children']);
        $comments = [];
        while ($this->leadsWithLineComment($children) && is_array($children[0])) {
            $comments[] = $children[0];
            $children = array_slice($children, 2);
        }
        if ($comments === []) {
            return null;
        }
        if ($children === []) {
            return $comments;
        }
        $node['children'] = $children;
        $comments[] = $node;

        return $comments;
    }

    /**
     * Whether inline nodes open with a line comment and the soft break after it.
     *
     * @param array<DecodedValue> $children
     */
    private function leadsWithLineComment(array $children): bool
    {
        $comment = $children[0] ?? null;
        $break = $children[1] ?? null;

        return is_array($comment) && ($comment['type'] ?? null) === 'comment' && ($comment['form'] ?? null) === 'line'
            && is_array($break) && ($break['type'] ?? null) === 'soft_break';
    }

    /**
     * The children of a paragraph without its trailing soft break and comment, and that comment.
     *
     * @param array<DecodedValue> $node
     *
     * @return array{array<DecodedValue>, array<DecodedValue>}|null
     */
    private function trailingComment(array $node): ?array
    {
        if (($node['type'] ?? null) !== 'paragraph' || !is_array($node['children'] ?? null)) {
            return null;
        }
        $children = array_values($node['children']);
        $count = count($children);
        $last = $children[$count - 1] ?? null;
        $before = $children[$count - 2] ?? null;
        if (!is_array($last) || ($last['type'] ?? null) !== 'comment' || !is_array($before) || ($before['type'] ?? null) !== 'soft_break') {
            return null;
        }

        return [array_slice($children, 0, -2), $last];
    }
}
