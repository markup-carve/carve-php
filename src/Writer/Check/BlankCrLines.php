<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Json\TreeEquality;

/**
 * C2-W-016, C2-W-117: a CR alone on the first line of a paragraph becomes part of the line ending, so the line reads as
 * a blank one above the paragraph. The local write reports that value. The rest of the paragraph still reads back.
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 * @internal
 */
final class BlankCrLines
{
    /**
     * Whether `$expected` reads back as `$actual` once those first lines are gone.
     */
    public function readBack(WriterState $w, Node $expected, Node $actual): bool
    {
        if (!$this->written($w)) {
            return false;
        }
        $changed = false;
        $kept = $this->without($expected->toArray(), $changed);

        return $changed && TreeEquality::fingerprint($kept) === $actual->print();
    }

    /**
     * How many such lines the inline content `$nodes` starts with.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $nodes
     */
    public function count(array $nodes): int
    {
        $at = 0;
        while (
            isset($nodes[$at + 2]) && $nodes[$at]->kind === NodeType::Text && $nodes[$at]->value === "\r"
            && $nodes[$at]->field('attrs') === null && $nodes[$at]->field('lang') === null
            && $nodes[$at + 1]->kind === NodeType::SoftBreak
        ) {
            $at += 2;
        }

        return intdiv($at, 2);
    }

    /**
     * The authored source of a group without the lines that hold only quote markers and a CR, and its span there.
     *
     * @param string|null $source
     * @param array{int|null, int|null} $span
     *
     * @return array{string|null, array{int|null, int|null}}
     */
    public function dropFrom(?string $source, array $span): array
    {
        [$start, $end] = $span;
        if ($source === null || $start === null || $end === null || $start < 0 || $end <= $start) {
            return [$source, $span];
        }
        $text = substr($source, $start, $end - $start);
        if (!str_contains($text, "\r\r\n")) {
            return [$source, $span];
        }
        $text = preg_replace('/^[ \t>]*\r\r\n/m', '', $text) ?? $text;

        return [$text, [0, strlen($text)]];
    }

    /**
     * Whether a written line ends in a CR, which the reader takes as part of the line ending.
     */
    public function written(WriterState $w): bool
    {
        foreach ($w->lines as $line) {
            if (str_ends_with($line, "\r")) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether `$expected` reads back as `$actual` once the CR at the end of each line of text is gone too.
     */
    public function onlyLineEndsLost(Node $expected, Node $actual): bool
    {
        $changed = false;

        return TreeEquality::fingerprint($this->trimLineEnds($this->without($expected->toArray(), $changed))) === $actual->print();
    }

    /**
     * @param array<array-key, DecodedValue> $tree
     *
     * @return array<array-key, DecodedValue>
     */
    private function trimLineEnds(array $tree): array
    {
        $nodes = array_is_list($tree);
        $given = $tree;
        foreach ($tree as $name => $value) {
            if (!is_array($value)) {
                continue;
            }
            $value = $this->trimLineEnds($value);
            if ($this->is($value, NodeType::Text) && is_string($value['value'] ?? null) && $this->endsLine($given, $name)) {
                $value['value'] = preg_replace('/\r$/D', '', $value['value']) ?? $value['value'];
                if ($value['value'] === '') {
                    unset($tree[$name]);

                    continue;
                }
            }
            $tree[$name] = $value;
        }

        if (!$nodes || count($tree) === count($given)) {
            return $tree;
        }
        // A last line of one CR ends the paragraph above it, so the break before it goes too.
        while (is_array($last = end($tree)) && $this->isBreak($last)) {
            array_pop($tree);
        }

        return array_values($tree);
    }

    /**
     * @param array<array-key, DecodedValue> $nodes
     * @param string|int $at
     */
    private function endsLine(array $nodes, string|int $at): bool
    {
        $next = is_int($at) ? $nodes[$at + 1] ?? [] : null;

        return $next === [] || (is_array($next) && $this->isBreak($next));
    }

    /**
     * @param array<array-key, DecodedValue> $tree
     * @param bool $changed
     *
     * @return array<array-key, DecodedValue>
     */
    private function without(array $tree, bool &$changed): array
    {
        $children = $tree['children'] ?? null;
        if ($this->is($tree, NodeType::Paragraph) && is_array($children) && !isset($tree['attrs']) && !isset($tree['lang'])) {
            $first = $this->firstKept(array_values($children));
            if ($first > 0) {
                $changed = true;
                $tree['children'] = array_slice(array_values($children), $first);
            }
        }
        foreach ($tree as $name => $value) {
            if (is_array($value)) {
                $tree[$name] = $this->without($value, $changed);
            }
        }

        return $tree;
    }

    /**
     * @param list<DecodedValue> $children
     */
    private function firstKept(array $children): int
    {
        $at = 0;
        while (isset($children[$at + 2])) {
            [$text, $break] = [$children[$at], $children[$at + 1]];
            if (!is_array($text) || !is_array($break) || !$this->isBareCr($text) || !$this->isBreak($break)) {
                break;
            }
            $at += 2;
        }

        return $at;
    }

    /**
     * @param array<array-key, DecodedValue> $node
     */
    private function isBareCr(array $node): bool
    {
        return $this->is($node, NodeType::Text) && ($node['value'] ?? null) === "\r"
            && !isset($node['attrs']) && !isset($node['lang']);
    }

    /**
     * @param array<array-key, DecodedValue> $node
     */
    private function isBreak(array $node): bool
    {
        return $this->is($node, NodeType::SoftBreak);
    }

    /**
     * @param array<array-key, DecodedValue> $node
     * @param \MarkupCarve\Carve\Ast\NodeType $kind
     */
    private function is(array $node, NodeType $kind): bool
    {
        $type = $node['type'] ?? null;

        return $type === $kind || $type === $kind->value;
    }
}
