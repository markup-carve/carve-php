<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Block\LineShapes;

/**
 * What the parsed blocks hold at the start of each line, asked for in growing line order with one forward pass
 * (carve-js write-check-stageb.ts `LineStarts`).
 *
 * @internal
 */
final class StageBLineStarts
{
    /**
     * @var string
     */
    public const CONTENT = 'content';

    /**
     * @var string
     */
    public const OPENER = 'opener';

    /**
     * @var string
     */
    public const LINE = 'line';

    /**
     * @var list<\MarkupCarve\Carve\Writer\Check\Node> The blocks still to visit, in reverse document order.
     */
    private array $pending;

    private ?Node $block;

    private int $child = 0;

    /**
     * The block that opened at the line last asked for.
     */
    public ?Node $opened = null;

    /**
     * The line below its attribute lines where the block that last opened has its own opener, or 0.
     */
    private int $openerBelow = 0;

    /**
     * @var list<string>|null The lines of the written source the blocks were parsed from, split where one is asked for.
     */
    private ?array $lines = null;

    /**
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $roots
     * @param string $source
     * @param array<string, true> $leafBlocks
     */
    public function __construct(array $roots, private readonly string $source, private readonly array $leafBlocks)
    {
        $this->pending = array_reverse($roots);
        $this->block = array_pop($this->pending);
        $this->enter();
    }

    /**
     * The inlines of a paragraph from the start of `line` on, OPENER where another block starts there, LINE where a
     * line of a line block starts there, CONTENT where a block has its own opener there below attribute lines, or null.
     *
     * @return list<\MarkupCarve\Carve\Writer\Check\Node>|string|null
     */
    public function at(int $line): array|string|null
    {
        if ($line === $this->openerBelow) {
            return self::CONTENT;
        }
        for ($block = $this->block; $block !== null; $block = $this->next()) {
            if ($block->line === null || $block->line > $line) {
                return null;
            }
            if ($block->line === $line) {
                return $this->starting($block);
            }
            if ($block->kind === NodeType::Paragraph && $this->endLine($block) >= $line) {
                return $this->continuing($block->children(), $line);
            }
            if ($this->openerLine($block) === $line) {
                $this->next();

                return self::CONTENT;
            }
        }

        return null;
    }

    /**
     * The line where `node` ends.
     */
    public function endLine(Node $node): int
    {
        $line = $node->line ?? 0;
        if ($node->start === null || $node->end === null || $node->end <= $node->start) {
            return $line;
        }

        return $line + substr_count($this->source, "\n", $node->start, $node->end - $node->start);
    }

    private function next(): ?Node
    {
        $this->block = array_pop($this->pending);
        $this->child = 0;
        $this->enter();

        return $this->block;
    }

    private function enter(): void
    {
        if ($this->block !== null && !isset($this->leafBlocks[$this->block->type])) {
            foreach (array_reverse($this->block->children()) as $child) {
                $this->pending[] = $child;
            }
        }
    }

    /**
     * @return list<\MarkupCarve\Carve\Writer\Check\Node>|string
     */
    private function starting(Node $block): array|string
    {
        if ($block->kind === NodeType::Paragraph) {
            return $block->children();
        }
        $this->openerBelow = $this->openerLine($block);
        $this->opened = $block;
        $this->next();

        return $block->kind === NodeType::Line ? self::LINE : self::OPENER;
    }

    /**
     * The inlines of a paragraph that continues on `line`, from its start on.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $kids
     * @param int $line
     *
     * @return list<\MarkupCarve\Carve\Writer\Check\Node>|null
     */
    private function continuing(array $kids, int $line): ?array
    {
        $count = count($kids);
        for (; $this->child + 1 < $count; $this->child++) {
            $next = $kids[$this->child + 1]->line;
            if ($next !== null && $next > $line) {
                return null;
            }
            if ($kids[$this->child]->isBreak() && $next === $line) {
                return array_slice($kids, $this->child + 1);
            }
        }

        return null;
    }

    /**
     * The line below attribute lines where `block` has its own opener, or 0. A container whose first child starts on
     * that line leaves it to the walk into that child.
     */
    private function openerLine(Node $block): int
    {
        if ($block->line === null || $block->kind === NodeType::Paragraph) {
            return 0;
        }
        $end = $this->endLine($block);
        $line = $block->line;
        $this->lines ??= explode("\n", $this->source);
        for (; $line < $end; $line++) {
            $text = rtrim(substr($this->lines[$line - 1] ?? '', ($block->column ?? 1) - 1), " \t");
            if (!LineShapes::attributeLine($text, 0, strlen($text), new Attrs())) {
                break;
            }
        }
        if ($line === $block->line) {
            return 0;
        }

        return !isset($this->leafBlocks[$block->type]) && ($block->children()[0] ?? null)?->line === $line ? 0 : $line;
    }
}
