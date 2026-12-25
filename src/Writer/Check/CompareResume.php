<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use MarkupCarve\Carve\Ast\NodeType;

/**
 * C2-W-088: the Stage B bare comparison goes on below a line of a paragraph that opened a block, and the repairs of
 * such a line join the bulk candidate; a port of carve-js write-check-stageb.ts `resumeLeafLine` to `repairContentLine`.
 *
 * @internal
 */
trait CompareResume
{
    /**
     * A paragraph in an item, up to the start of its second line.
     *
     * @var string
     */
    private const IN_ITEM = "- x\n  ";

    /**
     * Behind a paragraph whose first line read as another block, the comparison goes on from the next line of the
     * paragraph that a parsed paragraph starts or continues too. Always false: the blocks behind are not compared.
     *
     * @param \MarkupCarve\Carve\Writer\Check\Node $e
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $as
     * @param int $from
     */
    private function resumeLeafLine(Node $e, array $as, int $from): bool
    {
        $base = ($as[$from] ?? null)?->line;
        if ($base !== null) {
            $this->resumeLines($e, $base, $base + 1, array_slice($as, $from));
        }

        return false;
    }

    /**
     * The same for a paragraph whose parse `as[at]` ended on an earlier line, as a block opener interrupted it.
     *
     * @param \MarkupCarve\Carve\Writer\Check\Node $e
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $as
     * @param int $at
     */
    private function resumeEndedLeaf(Node $e, array $as, int $at): void
    {
        $a = $as[$at] ?? null;
        if (!$this->c->stageB || $a?->line === null || $a->kind !== NodeType::Paragraph || $at + 1 >= count($as)) {
            return;
        }
        $end = $this->lineStarts([])->endLine($a);
        // Only a parse with fewer lines than the tree paragraph's breaks ended early; others need no walk.
        $breaks = 0;
        foreach ($e->children() as $child) {
            $breaks += $child->isBreak() ? 1 : 0;
        }
        if ($breaks <= $end - $a->line) {
            return;
        }
        $this->resumeLines($e, $a->line, $end + 1, array_slice($as, $at + 1));
    }

    /**
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $roots
     */
    private function lineStarts(array $roots): StageBLineStarts
    {
        return new StageBLineStarts($roots, $this->c->source ?? '', self::LEAF_BLOCKS);
    }

    /**
     * Compares the inlines of paragraph `e` from its first line at or below `min` that a paragraph of `roots` reads
     * too. A line of `e` where `roots` opens another block reports its opener first (C2-W-092).
     *
     * @param \MarkupCarve\Carve\Writer\Check\Node $e
     * @param int $base
     * @param int $min
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $roots
     */
    private function resumeLines(Node $e, int $base, int $min, array $roots): void
    {
        if (!$this->c->stageB || $e->kind !== NodeType::Paragraph) {
            return;
        }
        $lines = $this->lineStarts($roots);
        $children = $e->children();
        $count = count($children);
        $line = $base;
        foreach ($children as $k => $node) {
            $line += substr_count($this->c->w->spell->inline($this->c->w, $node, $this->c->flags), "\n");
            if (!$node->isBreak() || $line < $min || $k + 1 === $count) {
                continue;
            }
            $found = $lines->at($line);
            // C2-W-092: a line of a line block opened above has no opener of its own; it is one where it would
            // interrupt `e`.
            if (
                $found === StageBLineStarts::OPENER
                || ($found === StageBLineStarts::LINE && $this->interruptsParagraph($children, $k + 1))
            ) {
                $this->escapeOpenedLine($children, $k + 1, $e);
                $this->repairOpenedLine(array_slice($children, $k + 1), $e, $lines->opened);
            } elseif ($found === StageBLineStarts::CONTENT) {
                $this->repairContentLine($children, $k + 1, $e);
            } elseif (is_array($found)) {
                $this->compareInlines(array_slice($children, $k + 1), $found, $e);

                return;
            }
        }
    }

    /**
     * Whether the line at `nodes[from]` opens a block behind a paragraph line.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $nodes
     * @param int $from
     */
    private function interruptsParagraph(array $nodes, int $from): bool
    {
        return $this->interruptsBehind("x\n", $nodes, $from);
    }

    /**
     * `interruptsParagraph()` in the container under comparison: at a content column a list marker interrupts too.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $nodes
     * @param int $from
     */
    private function interruptsInContainer(array $nodes, int $from): bool
    {
        return $this->interruptsBehind($this->c->atContentColumn ? self::IN_ITEM : "x\n", $nodes, $from);
    }

    /**
     * @param string $before
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $nodes
     * @param int $from
     */
    private function interruptsBehind(string $before, array $nodes, int $from): bool
    {
        $w = $this->c->w;
        // A node of the line may hold later lines, which are not the ones asked about.
        $end = $from;
        $count = count($nodes);
        while ($end < $count && !$nodes[$end]->isBreak()) {
            $end++;
        }
        $written = $w->spell->inlines($w, array_slice($nodes, $from, $end - $from), $this->c->flags);
        $line = $before . explode("\n", $written, 2)[0];
        $known = $w->shared->lineOpens[$line] ?? null;
        if ($known !== null || $w->exhausted()) {
            return $known ?? false;
        }
        $blocks = self::parseChunk($w, $line)->children();
        if ($before === self::IN_ITEM && count($blocks) === 1) {
            $items = $blocks[0]->children();
            $blocks = count($items) === 1 ? $items[0]->children() : $blocks;
        }
        $opens = count($blocks) !== 1 || $blocks[0]->kind !== NodeType::Paragraph;
        $w->shared->lineOpens[$line] = $opens;

        return $opens;
    }

    /**
     * The line at `nodes[from]` opened a block in the parse; its opener takes the escape unless it holds one.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $nodes
     * @param \MarkupCarve\Carve\Writer\Check\Node $owner
     * @param int $from
     */
    private function escapeOpenedLine(array $nodes, int $from, Node $owner): void
    {
        $first = $nodes[$from] ?? null;
        if ($first?->kind === NodeType::Text && !$this->isEscaped($first, 0)) {
            $this->escapeLineStart($nodes, $from, $owner);
        }
    }

    /**
     * C2-W-088, C2-W-125: the line at the start of `nodes`, a line of paragraph `owner`, opened the block `opened` in
     * the bare parse, so the comparison does not read its content. The repair rows apply to its nodes as they read
     * behind the line escape `opener` places: the line is written with it and parsed alone, and its repairs join the
     * bulk candidate. Its constructs are reported only where `opened` holds the line as inline content.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $nodes
     * @param \MarkupCarve\Carve\Writer\Check\Check|null $opener
     * @param \MarkupCarve\Carve\Writer\Check\Node|null $opened
     * @param \MarkupCarve\Carve\Writer\Check\Node $owner
     */
    private function repairOpenedLine(array $nodes, Node $owner, ?Node $opened, ?Check $opener = null): void
    {
        $c = $this->c;
        $opener ??= $c;
        if (!$c->stageB || $c->rescueRound || $owner->kind !== NodeType::Paragraph) {
            return;
        }
        $line = self::lineNodes($nodes);
        $leaf = $opened === null ? null : $this->lineLeaf($opened);
        // Plain text on both sides: the leaf already read the line's content as the tree holds it.
        if ($leaf !== null && self::allText([...$line, ...self::lineNodes($leaf->children())])) {
            return;
        }
        $probeWriter = Respell::isolatedProbeWriter($c->w);
        $escaped = false;
        foreach ($line as $text) {
            if ($text->kind !== NodeType::Text) {
                continue;
            }
            $id = spl_object_id($text);
            foreach (array_keys($opener->lineEscapes[$id] ?? []) as $at) {
                $offsets = [...$probeWriter->escapes[$id] ?? [], $at];
                sort($offsets);
                $probeWriter->escapes[$id] = $offsets;
                $probeWriter->escaped[$id] = $text;
                $escaped = true;
            }
        }
        if (!$escaped) {
            return;
        }
        $source = $probeWriter->spell->inlines($probeWriter, $line, $c->flags) . "\n";
        $parsed = self::parseChunk($c->w, $source)->children();
        if (count($parsed) !== 1 || $parsed[0]->kind !== NodeType::Paragraph) {
            return;
        }
        $probe = new Check($c->w);
        $probe->stageB = true;
        $probe->flags = $c->flags;
        $probe->source = $source;
        $report = $opener === $c && $leaf !== null;
        $probe->compare()->compareInlines($line, $parsed[0]->children(), $owner);
        foreach ($probe->escapes as $escape) {
            $c->openedLines[] = [$escape, $report && Check::has($probe->constructs, $escape)];
        }
    }

    /**
     * The line at `nodes[from]` starts the content of a leaf that opened on an attribute line above it. Its opener is
     * no reported construct; its repairs are read behind the escape a bulk kind or a verify parse would give it.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $nodes
     * @param \MarkupCarve\Carve\Writer\Check\Node $owner
     * @param int $from
     */
    private function repairContentLine(array $nodes, int $from, Node $owner): void
    {
        $line = array_slice($nodes, $from);
        $proposed = new Check($this->c->w);
        $proposed->stageB = true;
        // The line alone: its own opener takes the escape, not the attribute lines above it.
        $proposed->compare()->escapeLineStart($line, 0, $owner);
        $this->repairOpenedLine($line, $owner, null, $proposed);
    }

    /**
     * The leaf of `opened` that holds the inlines of its first line, as a heading does, or null.
     */
    private function lineLeaf(Node $opened): ?Node
    {
        $line = $opened->line;
        for ($node = $opened; $node !== null && $node->line === $line; $node = $node->children()[0] ?? null) {
            if (isset(self::LEAF_BLOCKS[$node->type])) {
                return ($node->children()[0] ?? null)?->line === $line ? $node : null;
            }
        }

        return null;
    }

    /**
     * The nodes of `nodes` before its first break.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $nodes
     *
     * @return list<\MarkupCarve\Carve\Writer\Check\Node>
     */
    private static function lineNodes(array $nodes): array
    {
        foreach ($nodes as $at => $node) {
            if ($node->isBreak()) {
                return array_slice($nodes, 0, $at);
            }
        }

        return $nodes;
    }

    /**
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $nodes
     */
    private static function allText(array $nodes): bool
    {
        foreach ($nodes as $node) {
            if ($node->kind !== NodeType::Text) {
                return false;
            }
        }

        return true;
    }
}
