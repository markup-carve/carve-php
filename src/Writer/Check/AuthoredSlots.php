<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use Generator;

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

    public function __construct(private readonly WriterState $w)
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
            // Container prefixes inside multiline atoms need the block fallback's prefix handling.
            if (str_contains($slice, "\n") && substr_count($slice, "\n") !== $this->breakCount($before)) {
                continue;
            }
            $out .= substr($written, $cursor, $left - $cursor) . $slice;
            $previous = $end;
            $cursor = $right;
        }

        return $cursor === 0 ? null : $out . substr($written, $cursor);
    }

    /**
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $nodes
     */
    private function breakCount(array $nodes): int
    {
        $breaks = 0;
        foreach ($nodes as $node) {
            if ($node->isBreak()) {
                $breaks++;
            }
        }

        return $breaks;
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
}
