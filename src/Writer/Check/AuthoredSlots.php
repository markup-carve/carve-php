<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use Closure;
use Generator;
use MarkupCarve\Carve\Ast\NodeType;

/**
 * C2-W-088. Copy changed inline ranges into the written group, retaining its markers and canonical siblings.
 * The caller checks the complete group before accepting the result.
 *
 * @phpstan-type Inlines non-empty-list<\MarkupCarve\Carve\Writer\Check\Node>
 * @internal
 */
final class AuthoredSlots
{
    private readonly KindSlots $slots;

    /**
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param \Closure(string): string $trimLine
     */
    public function __construct(private readonly WriterState $w, private readonly Closure $trimLine)
    {
        $this->slots = new KindSlots();
    }

    public function restore(string $source, string $written): ?string
    {
        $from = Compare::parseChunk($this->w, $source);
        $to = Compare::parseChunk($this->w, $written);
        $out = '';
        $cursor = 0;
        $previous = 0;
        foreach ($this->pairs($from, $to) as [$before, $after]) {
            $start = $before[0]->start;
            $end = $before[count($before) - 1]->end;
            $left = $after[0]->start;
            $right = $after[count($after) - 1]->end;
            if ($start === null || $end === null || $left === null || $right === null) {
                continue;
            }
            if ($start < $previous || $left < $cursor || $end <= $start || $right <= $left) {
                continue;
            }
            $slice = substr($source, $start, $end - $start);
            if (str_contains($slice, "\n")) {
                $slice = $this->multiline($slice, $before);
                if ($slice === null) {
                    continue;
                }
            }
            $out .= substr($written, $cursor, $left - $cursor) . $slice;
            $previous = $end;
            $cursor = $right;
        }

        return $cursor === 0 ? null : $out . substr($written, $cursor);
    }

    /**
     * Leave multiline braced comments to block recovery, which rebuilds their container prefixes.
     * A trailing backslash inside a line comment never escapes the following blank.
     *
     * @param string $slice
     * @param non-empty-list<\MarkupCarve\Carve\Writer\Check\Node> $nodes
     */
    private function multiline(string $slice, array $nodes): ?string
    {
        $lines = explode("\n", $slice);
        $pending = $nodes;
        while (($node = array_pop($pending)) !== null) {
            if ($node->kind === NodeType::Comment) {
                if (str_contains($node->value ?? '', "\n")) {
                    return null;
                }
                $index = $node->line - $nodes[0]->line;
                if ($node->string('form') === 'line' && isset($lines[$index])) {
                    $lines[$index] = rtrim($lines[$index], " \t");
                }
            }
            array_push($pending, ...$node->children());
        }

        for ($i = 0, $last = count($lines) - 1; $i < $last; $i++) {
            $lines[$i] = ($this->trimLine)($lines[$i]);
        }

        return implode("\n", $lines);
    }

    /**
     * @return \Generator<int, array{Inlines, Inlines}>
     */
    private function pairs(Node $from, Node $to): Generator
    {
        if ($from->kind !== $to->kind) {
            return;
        }
        $lists = $this->slots->inlineLists($to);
        foreach ($this->slots->inlineLists($from) as $index => $before) {
            $after = $lists[$index] ?? [];
            if ($from->kind === NodeType::CellParagraph && (!$this->oneRow($before) || !$this->oneRow($after))) {
                continue;
            }
            if ($before !== [] && $after !== [] && !$this->w->roundState()->groupEqual($before, $after)) {
                yield [$before, $after];
            }
        }
        if (!Compare::isInlineParent($from)) {
            $children = $to->children();
            foreach ($from->children() as $index => $child) {
                if (isset($children[$index])) {
                    yield from $this->pairs($child, $children[$index]);
                }
            }
        }
        $caption = $this->slots->caption($from);
        $target = $this->slots->caption($to);
        if ($caption !== null && $target !== null) {
            yield from $this->pairs($caption, $target);
        }
    }

    /**
     * Separate cell fragments can enclose other cells' bytes.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $nodes
     */
    private function oneRow(array $nodes): bool
    {
        foreach ($nodes as $node) {
            if ($node->start === null || $node->line !== $nodes[0]->line) {
                return false;
            }
        }

        return true;
    }
}
