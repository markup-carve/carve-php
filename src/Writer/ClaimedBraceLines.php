<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Block\LineShapes;

/**
 * C2-W-088, C2-W-125 (carve#7961): the bare read takes the leading lines of a paragraph as attribute lines of the
 * block below, the first of them holding an inline node. That line takes the row-one backslash, which gives no kind;
 * the first line of plain text among them reports its line kind `{`.
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 *
 * @internal
 */
final class ClaimedBraceLines
{
    /**
     * @param \MarkupCarve\Carve\Writer\NodeRead $read
     * @param array<int, true> $attached The start of each block the read gave attributes.
     * @param array<string, array{int, int}> $ranges The candidate range of each text, by path.
     * @param array<string, array<int, true>> $openers
     */
    private function __construct(
        private readonly NodeRead $read,
        private readonly array $attached,
        private readonly array $ranges,
        private array &$openers,
    ) {
    }

    /**
     * @param \MarkupCarve\Carve\Writer\NodeRead $read
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue> $expected
     * @param array<string, true> $attached The keys of the read nodes that hold attributes, `type\0start`.
     * @param array<string, array{int, int}> $ranges
     * @param array<string, array<int, true>> $openers
     */
    public static function report(NodeRead $read, Node|array $expected, array $attached, array $ranges, array &$openers): void
    {
        if ($attached === [] || $ranges === []) {
            return;
        }
        $starts = [];
        foreach ($attached as $key => $_) {
            $starts[(int)substr($key, (int)strpos($key, "\0") + 1)] = true;
        }
        (new self($read, $starts, $ranges, $openers))->visit($expected, '');
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue> $node
     * @param string $path
     */
    private function visit(Node|array $node, string $path): void
    {
        $children = $this->read->childList($node);
        if ($this->read->is($node, NodeType::Paragraph)) {
            $this->paragraph($children, $path);

            return;
        }
        foreach ($children as $i => $child) {
            $this->visit($child, $path . '/children/' . $i);
        }
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Ast\Node|array<DecodedValue>> $children
     * @param string $path
     */
    private function paragraph(array $children, string $path): void
    {
        $start = $this->ranges[$path . '/children/0'][0] ?? null;
        if ($start === null || !isset($this->attached[$start])) {
            return;
        }
        $lines = $this->lines($children);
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
     * @param array<int, \MarkupCarve\Carve\Ast\Node|array<DecodedValue>> $children
     * @param string $path
     */
    private function lineBraces(array $children, string $path): void
    {
        $start = true;
        foreach ($children as $i => $child) {
            if ($start && $this->read->is($child, NodeType::Text) && str_starts_with($this->read->value($child), '{')) {
                $this->openers[$path . '/children/' . $i][0] = true;
            }
            $start = $this->isBreak($child);
        }
    }

    /**
     * The leading lines of `children` whose bare form is a whole attribute block: the index of each line's first node
     * and whether that node is the whole line. Empty where no line below takes them (CC-3339).
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node|array<DecodedValue>> $children
     *
     * @return array<int, array{int, bool}>
     */
    private function lines(array $children): array
    {
        $lines = [];
        $start = 0;
        $line = '';
        foreach ($children as $i => $child) {
            if (!$this->isBreak($child)) {
                $bare = $this->bare($child);
                if ($bare === null) {
                    return $lines;
                }
                $line .= $bare;

                continue;
            }
            if (!$this->attributeLine($children[$start], $line)) {
                return $lines;
            }
            $lines[] = [$start, $i === $start + 1];
            $start = $i + 1;
            $line = '';
        }
        $last = $children[$start] ?? null;

        return $last !== null && !$this->attributeLine($last, $line) ? $lines : [];
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue> $first
     * @param string $line
     */
    private function attributeLine(Node|array $first, string $line): bool
    {
        $text = rtrim($line, " \t");

        return $this->read->is($first, NodeType::Text) && str_starts_with($text, '{')
            && LineShapes::attributeLine($text, 0, strlen($text), new Attrs());
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue> $node
     */
    private function isBreak(Node|array $node): bool
    {
        return $this->read->isAny($node, [NodeType::SoftBreak, NodeType::HardBreak]);
    }

    /**
     * The bare spelling of an inline that can stand in an attribute block, or null.
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue> $node
     */
    private function bare(Node|array $node): ?string
    {
        return match ($this->read->kind($node)) {
            NodeType::Text => $this->read->value($node),
            NodeType::Tag => '#' . $this->read->name($node),
            default => null,
        };
    }
}
