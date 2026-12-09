<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Block\LineShapes;

/**
 * C2-W-088, C2-W-125 (carve#7961): the bare read takes the leading lines of a paragraph as attribute lines of the
 * block below, the first of them holding an inline node. That line takes the row-one backslash, which gives no kind;
 * the first line of plain text among them reports its line kind `{`.
 *
 * @internal
 */
final class ClaimedBraceLines
{
    /**
     * @param array<int, true> $attached The start of each block the read gave attributes.
     * @param array<string, array{int, int}> $ranges The candidate range of each text, by path.
     * @param array<string, array<int, true>> $openers
     */
    private function __construct(
        private readonly array $attached,
        private readonly array $ranges,
        private array &$openers,
    ) {
    }

    /**
     * @param array<string, mixed> $expected
     * @param array<string, true> $attached The keys of the read nodes that hold attributes, `type\0start`.
     * @param array<string, array{int, int}> $ranges
     * @param array<string, array<int, true>> $openers
     */
    public static function report(array $expected, array $attached, array $ranges, array &$openers): void
    {
        if ($attached === [] || $ranges === []) {
            return;
        }
        $starts = [];
        foreach ($attached as $key => $_) {
            $starts[(int)substr($key, (int)strpos($key, "\0") + 1)] = true;
        }
        (new self($starts, $ranges, $openers))->visit($expected, '');
    }

    /**
     * @param array<mixed> $node
     * @param string $path
     */
    private function visit(array $node, string $path): void
    {
        $children = is_array($node['children'] ?? null) ? $node['children'] : [];
        if (($node['type'] ?? '') === 'paragraph') {
            $this->paragraph($children, $path);

            return;
        }
        foreach ($children as $i => $child) {
            if (is_array($child)) {
                $this->visit($child, $path . '/children/' . $i);
            }
        }
    }

    /**
     * @param array<mixed> $children
     * @param string $path
     */
    private function paragraph(array $children, string $path): void
    {
        $start = $this->ranges[$path . '/children/0'][0] ?? null;
        if ($start === null || !isset($this->attached[$start])) {
            return;
        }
        $lines = self::lines($children);
        if ($lines === [] || $lines[0][1]) {
            return;
        }
        foreach ($lines as [, $plain]) {
            if ($plain) {
                $this->lineBraces($children, $path);

                return;
            }
        }
    }

    /**
     * The line kind `{`: the brace that starts each line of the leaf.
     *
     * @param array<mixed> $children
     * @param string $path
     */
    private function lineBraces(array $children, string $path): void
    {
        $start = true;
        foreach ($children as $i => $child) {
            $type = is_array($child) ? ($child['type'] ?? '') : '';
            if ($start && $type === 'text' && is_string($child['value'] ?? null) && str_starts_with($child['value'], '{')) {
                $this->openers[$path . '/children/' . $i][0] = true;
            }
            $start = $type === 'soft_break' || $type === 'hard_break';
        }
    }

    /**
     * The leading lines of `children` whose bare form is a whole attribute block: the index of each line's first node
     * and whether that node is the whole line. Empty where no line below takes them (CC-3339).
     *
     * @param array<mixed> $children
     *
     * @return array<int, array{int, bool}>
     */
    private static function lines(array $children): array
    {
        $lines = [];
        $start = 0;
        $line = '';
        foreach ($children as $i => $child) {
            $type = is_array($child) ? ($child['type'] ?? '') : '';
            if ($type !== 'soft_break' && $type !== 'hard_break') {
                $bare = is_array($child) ? self::bare($child) : null;
                if ($bare === null) {
                    return $lines;
                }
                $line .= $bare;

                continue;
            }
            $first = $children[$start] ?? null;
            if (!is_array($first) || !self::attributeLine($first, $line)) {
                return $lines;
            }
            $lines[] = [$start, $i === $start + 1];
            $start = $i + 1;
            $line = '';
        }

        $last = $children[$start] ?? null;

        return is_array($last) && !self::attributeLine($last, $line) ? $lines : [];
    }

    /**
     * @param array<mixed> $first
     * @param string $line
     */
    private static function attributeLine(array $first, string $line): bool
    {
        $text = rtrim($line, " \t");

        return ($first['type'] ?? '') === 'text' && str_starts_with($text, '{')
            && LineShapes::attributeLine($text, 0, strlen($text), new Attrs());
    }

    /**
     * The bare spelling of an inline that can stand in an attribute block, or null.
     *
     * @param array<mixed> $node
     */
    private static function bare(array $node): ?string
    {
        $type = $node['type'] ?? '';
        $value = match ($type) {
            'text' => $node['value'] ?? null,
            'tag' => is_string($node['name'] ?? null) ? '#' . $node['name'] : null,
            default => null,
        };

        return is_string($value) ? $value : null;
    }
}
