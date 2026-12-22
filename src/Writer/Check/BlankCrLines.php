<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Json\TreeEquality;

/**
 * C2-W-016, C2-W-117: a CR alone on the first line of a paragraph becomes part of the line ending, so the line reads as
 * a blank one above the paragraph. The local write reports that value. The rest of the paragraph still reads back.
 *
 * @internal
 */
final class BlankCrLines
{
    /**
     * Whether `$expected` reads back as `$actual` once those first lines are gone.
     */
    public static function readBack(WriterState $w, Node $expected, Node $actual): bool
    {
        if (!self::written($w)) {
            return false;
        }
        $changed = false;
        $kept = self::without($expected->toArray(), $changed);

        return $changed && TreeEquality::fingerprint($kept) === $actual->print();
    }

    /**
     * How many such lines the inline content `$nodes` starts with.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $nodes
     */
    public static function count(array $nodes): int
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
    public static function dropFrom(?string $source, array $span): array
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
    public static function written(WriterState $w): bool
    {
        foreach ($w->lines as $line) {
            if (str_ends_with($line, "\r")) {
                return true;
            }
        }

        return false;
    }

    /**
     * The tree without such lines and without the CR at the end of any other line of text.
     *
     * @param array<mixed> $tree
     *
     * @return array<mixed>
     */
    public static function withoutLineEnds(array $tree): array
    {
        $changed = false;

        return self::trimLineEnds(self::without($tree, $changed));
    }

    /**
     * @param array<mixed> $tree
     *
     * @return array<mixed>
     */
    private static function trimLineEnds(array $tree): array
    {
        $nodes = array_is_list($tree);
        $given = $tree;
        foreach ($tree as $name => $value) {
            if (!is_array($value)) {
                continue;
            }
            $value = self::trimLineEnds($value);
            if (self::is($value, NodeType::Text) && is_string($value['value'] ?? null) && self::endsLine($given, $name)) {
                $value['value'] = rtrim($value['value'], "\r");
                if ($value['value'] === '') {
                    unset($tree[$name]);

                    continue;
                }
            }
            $tree[$name] = $value;
        }

        return $nodes ? array_values($tree) : $tree;
    }

    /**
     * @param array<mixed> $nodes
     * @param string|int $at
     */
    private static function endsLine(array $nodes, string|int $at): bool
    {
        return is_int($at) && (!isset($nodes[$at + 1]) || self::isBreak($nodes[$at + 1]));
    }

    /**
     * @param array<mixed> $tree
     * @param bool $changed
     *
     * @return array<mixed>
     */
    private static function without(array $tree, bool &$changed): array
    {
        $children = $tree['children'] ?? null;
        if (self::is($tree, NodeType::Paragraph) && is_array($children) && !isset($tree['attrs']) && !isset($tree['lang'])) {
            $first = self::firstKept(array_values($children));
            if ($first > 0) {
                $changed = true;
                $tree['children'] = array_slice(array_values($children), $first);
            }
        }
        foreach ($tree as $name => $value) {
            if (is_array($value)) {
                $tree[$name] = self::without($value, $changed);
            }
        }

        return $tree;
    }

    /**
     * @param list<mixed> $children
     */
    private static function firstKept(array $children): int
    {
        $at = 0;
        while (self::isBareCr($children[$at] ?? null) && self::isBreak($children[$at + 1] ?? null) && isset($children[$at + 2])) {
            $at += 2;
        }

        return $at;
    }

    private static function isBareCr(mixed $node): bool
    {
        return is_array($node) && self::is($node, NodeType::Text) && ($node['value'] ?? null) === "\r"
            && !isset($node['attrs']) && !isset($node['lang']);
    }

    private static function isBreak(mixed $node): bool
    {
        return is_array($node) && self::is($node, NodeType::SoftBreak);
    }

    /**
     * @param array<mixed> $node
     * @param \MarkupCarve\Carve\Ast\NodeType $kind
     */
    private static function is(array $node, NodeType $kind): bool
    {
        $type = $node['type'] ?? null;

        return $type === $kind || $type === $kind->value;
    }
}
