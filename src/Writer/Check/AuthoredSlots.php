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
     * @var array<string, list<string>> The authored lines of each restored paragraph of several lines, with what stands
     *   before their content.
     */
    private array $authoredLines = [];

    /**
     * @var array<string, true> The paragraphs whose lazy lines keep their authored prefix.
     */
    private array $lazy = [];

    /**
     * @var array<string, int> The line each paragraph of the last write starts at, by path.
     */
    private array $starts = [];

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
            // `$source` holds no CR-only first line, but the write still spells it.
            $blank = $host->kind === NodeType::Paragraph ? (new BlankCrLines())->count($wanted) : 0;
            $wanted = array_slice($wanted, 2 * $blank);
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
                // The indentation inside a braced comment is its content, not a prefix of the paragraph.
                if ($host->kind === NodeType::Paragraph && !$this->holdsMultilineComment($before)) {
                    $this->authoredLines[$path] = [...array_fill(0, $blank, ''), ...explode("\n", $slice)];
                }
                $leaf = $host->readonly();
                $slice = $leaf === null ? null : $normalize($source, $leaf);
                if ($slice === null) {
                    continue;
                }
            }
            $this->content[$path] = str_repeat("\r\n", $blank) . $this->terminal($this->trimComments($slice, $before), $last, $host, $path);
        }
    }

    /**
     * C2-W-088: a lazy line can open a block at the writer's content column. Each paragraph that can hold one, in
     * document order.
     *
     * @return list<string>
     */
    public function lazyPaths(): array
    {
        return array_values(array_filter(
            array_keys($this->authoredLines),
            fn (string $path): bool => isset($this->content[$path]),
        ));
    }

    /**
     * Lets the lazy lines of the paragraph at `$path` keep their authored prefix, in `$lines` and every later write.
     *
     * @param string $path
     * @param list<string> $lines The lines of the last write.
     *
     * @return list<string>
     */
    public function keepLazyLines(string $path, array $lines): array
    {
        $this->lazy[$path] = true;

        return $this->withLazyLinesOf($path, $lines);
    }

    /**
     * Puts the authored prefix back on the lazy lines of the kept paragraphs.
     *
     * @param list<string> $lines The written lines of the group.
     * @param array<string, int> $starts The line each paragraph starts at, by path.
     *
     * @return list<string>
     */
    public function withLazyLines(array $lines, array $starts): array
    {
        $this->starts = $starts;
        foreach (array_keys($this->lazy) as $path) {
            $lines = $this->withLazyLinesOf($path, $lines);
        }

        return $lines;
    }

    /**
     * @param string $path
     * @param list<string> $lines
     *
     * @return list<string>
     */
    private function withLazyLinesOf(string $path, array $lines): array
    {
        $start = $this->starts[substr($path, 0, -strlen('/children'))] ?? null;
        if ($start === null) {
            return $lines;
        }
        foreach (explode("\n", $this->content[$path]) as $at => $content) {
            $raw = rtrim($this->authoredLines[$path][$at] ?? '', " \t");
            if ($at > 0 && isset($lines[$start + $at]) && $this->lessIndented($raw, $lines[$start + $at], $content)) {
                $lines[$start + $at] = $raw;
            }
        }

        return $lines;
    }

    private function lessIndented(string $raw, string $written, string $content): bool
    {
        return $content !== '' && strlen($raw) < strlen($written)
            && str_ends_with($raw, $content) && str_ends_with($written, $content)
            && ltrim($raw, " \t") === ltrim($written, " \t");
    }

    /**
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $nodes
     */
    private function holdsMultilineComment(array $nodes): bool
    {
        while (($node = array_pop($nodes)) !== null) {
            if ($node->kind === NodeType::Comment && str_contains($node->value ?? '', "\n")) {
                return true;
            }
            array_push($nodes, ...$node->children());
        }

        return false;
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
