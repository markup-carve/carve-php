<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use Closure;
use Generator;
use MarkupCarve\Carve\Ast\NodeType;

/**
 * C2-W-088. Collect only the inline slots that failed readback, keyed by their group-local writer paths.
 *
 * @phpstan-type Inlines non-empty-list<\MarkupCarve\Carve\Writer\Check\Node>
 * @internal
 */
final class AuthoredSlots
{
    /**
     * @var array<string, string>
     */
    public array $content = [];

    /**
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param string $source
     * @param \Closure(string, \MarkupCarve\Carve\Ast\Node): ?string $normalize
     */
    public function collect(WriterState $w, array $group, string $source, Closure $normalize): void
    {
        $from = Compare::parseChunk($w, $source);
        $to = Compare::parseChunk($w, implode("\n", $w->lines) . "\n");
        $expected = Node::of(NodeType::Document, $group);
        foreach ($this->pairs($from, $to, $expected, '') as $path => [$host, $before, $after, $wanted]) {
            if ($w->roundState()->groupEqual($wanted, $after) || !$w->roundState()->groupEqual($wanted, $before)) {
                continue;
            }
            $start = $before[0]->start;
            $last = $before[count($before) - 1];
            if ($start === null || $last->end === null || $last->end <= $start) {
                continue;
            }
            $slice = substr($source, $start, $last->end - $start);
            if (str_contains($slice, "\n")) {
                $leaf = $host->readonly();
                $slice = $leaf === null ? null : $normalize($source, $leaf);
                if ($slice === null) {
                    continue;
                }
            }
            $this->content[$path] = $this->terminal($this->trimComments($slice, $before), $last, $host, $path);
        }
    }

    private function terminal(string $slice, Node $last, Node $host, string $path): string
    {
        if ($last->kind !== NodeType::Comment && !$last->isBreak()) {
            return $slice;
        }
        $closed = $host->kind === NodeType::LeafExtension || $host->kind === NodeType::CellParagraph
            || str_ends_with($path, '/title');

        return rtrim($slice, " \t") . ($closed && $last->kind === NodeType::HardBreak ? ' ' : '');
    }

    /**
     * A line comment's final backslash cannot escape a trailing blank.
     *
     * @param string $slice
     * @param non-empty-list<\MarkupCarve\Carve\Writer\Check\Node> $nodes
     */
    private function trimComments(string $slice, array $nodes): string
    {
        if (!str_contains($slice, "\n")) {
            return $slice;
        }
        $lines = explode("\n", $slice);
        foreach ($nodes as $node) {
            if ($node->kind === NodeType::Comment && $node->string('form') === 'line') {
                $index = $node->line - $nodes[0]->line;
                if (isset($lines[$index])) {
                    $lines[$index] = rtrim($lines[$index], " \t");
                }
            }
        }

        return implode("\n", $lines);
    }

    /**
     * @return \Generator<string, array{\MarkupCarve\Carve\Writer\Check\Node, Inlines, list<\MarkupCarve\Carve\Writer\Check\Node>, Inlines}>
     */
    private function pairs(Node $from, ?Node $to, Node $expected, string $path): Generator
    {
        if ($from->kind !== $expected->kind) {
            return;
        }
        $slots = new KindSlots();
        $to = $to?->kind === $expected->kind ? $to : null;
        $lists = $to === null ? [] : $slots->inlineLists($to);
        $wanted = $slots->inlineLists($expected);
        foreach ($slots->inlineLists($from) as $index => $before) {
            if ($before === [] || empty($wanted[$index])) {
                continue;
            }
            if ($from->kind === NodeType::CellParagraph && !$this->oneRow($before)) {
                continue;
            }
            $key = $index === 0 && $from->hasSlot('title') ? '/title' : '/children';

            yield $path . $key => [$from, $before, $lists[$index] ?? [], $wanted[$index]];
        }
        if (!Compare::isInlineParent($expected)) {
            yield from $this->childPairs($from, $to, $expected, $path);
        }
        $caption = $slots->caption($from);
        $target = $slots->caption($expected);
        if ($caption !== null && $target !== null) {
            $read = $to === null ? null : $slots->caption($to);
            $suffix = $expected->kind === NodeType::BlockExtension ? '/fallback/0/caption' : '/caption';

            yield from $this->pairs($caption, $read, $target, $path . $suffix);
        }
    }

    /**
     * Attribute lines can extend a host's slice across comments already emitted by another group.
     *
     * @return \Generator<string, array{\MarkupCarve\Carve\Writer\Check\Node, Inlines, list<\MarkupCarve\Carve\Writer\Check\Node>, Inlines}>
     */
    private function childPairs(Node $from, ?Node $to, Node $expected, string $path): Generator
    {
        $children = $from->children();
        $written = $to?->children() ?? [];
        $at = 0;
        foreach ($expected->children() as $index => $target) {
            while ($target->kind !== NodeType::Comment && ($children[$at]->kind ?? null) === NodeType::Comment) {
                $at++;
            }
            if (isset($children[$at])) {
                yield from $this->pairs($children[$at], $written[$index] ?? null, $target, $path . '/children/' . $index);
            }
            $at++;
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
