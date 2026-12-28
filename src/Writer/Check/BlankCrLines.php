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
     * Whether `$expected` reads back as `$actual` once those first lines and the CR at the end of each other line of text
     * are gone.
     */
    public function readBack(WriterState $w, Node $expected, Node $actual, ?bool $crEnds = null): bool
    {
        return ($crEnds ?? $this->written($w)) && $this->losesOnlyEnds([$expected], [$actual]);
    }

    /**
     * As `readBack()` for each block, where a written line is known to end in a CR.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $expected
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $actual
     */
    public function losesOnlyEnds(array $expected, array $actual): bool
    {
        if (count($expected) !== count($actual)) {
            return false;
        }
        foreach ($expected as $at => $block) {
            if (TreeEquality::fingerprint($this->trimLineEnds($this->without($block->toArray()))) !== $actual[$at]->print()) {
                return false;
            }
        }

        return true;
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
     * Whether a line of the authored source `$text` ends in a CR or in a CR and blanks.
     */
    public function endsLine(string $text): bool
    {
        return preg_match('/\r[ \t]*(?:\n|$)/', $text) === 1;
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
     * The tree without the CR at the end of each line of a paragraph or heading.
     *
     * @param array<array-key, DecodedValue> $tree
     *
     * @return array<array-key, DecodedValue>
     */
    private function trimLineEnds(array $tree): array
    {
        $lines = $this->is($tree, NodeType::Paragraph) || $this->is($tree, NodeType::Heading);
        foreach ($tree as $name => $value) {
            if (is_array($value)) {
                $tree[$name] = $lines && $name === 'children' ? $this->trimmedLines($value) : $this->trimLineEnds($value);
            }
        }

        return $tree;
    }

    /**
     * @param array<array-key, DecodedValue> $nodes The inline content of a paragraph or heading.
     *
     * @return list<DecodedValue>
     */
    private function trimmedLines(array $nodes): array
    {
        $nodes = array_values($nodes);
        $kept = [];
        foreach ($nodes as $at => $node) {
            $next = $nodes[$at + 1] ?? [];
            $ends = $next === [] || (is_array($next) && $this->isBreak($next));
            if ($ends && is_array($node) && $this->is($node, NodeType::Text) && is_string($node['value'] ?? null)) {
                if (str_ends_with($node['value'], "\r")) {
                    $node['value'] = rtrim(substr($node['value'], 0, -1), " \t");
                }
                if ($node['value'] === '') {
                    continue;
                }
            }
            $kept[] = $node;
        }
        // A last line of one CR ends the paragraph above it, so the break before it goes too.
        $dropped = count($kept) < count($nodes);
        while ($dropped && is_array($last = end($kept)) && $this->isBreak($last)) {
            array_pop($kept);
        }

        return $kept;
    }

    /**
     * @param array<array-key, DecodedValue> $tree
     *
     * @return array<array-key, DecodedValue>
     */
    private function without(array $tree): array
    {
        $children = $tree['children'] ?? null;
        if ($this->is($tree, NodeType::Paragraph) && is_array($children) && !isset($tree['attrs']) && !isset($tree['lang'])) {
            $first = $this->firstKept(array_values($children));
            if ($first > 0) {
                $tree['children'] = array_slice(array_values($children), $first);
            }
        }
        foreach ($tree as $name => $value) {
            if (is_array($value)) {
                $tree[$name] = $this->without($value);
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
