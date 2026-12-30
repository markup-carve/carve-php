<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Lint;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Ast\Value\Position;

/**
 * What the claims can hide from a lint, read from the tree before them: the containers open at each bare colon run, and
 * the control comments. It keeps records of the bare runs and of the blocks around a run only, since the lines of the
 * claimed tree are live beside it.
 *
 * @internal
 */
final class UnclaimedFacts
{
    /**
     * @var array<int, array{int, int}> The byte range of each line-ending colon run, by line index.
     */
    private array $runs = [];

    /**
     * @var list<int> The line index of each of these runs.
     */
    private array $runLines = [];

    /**
     * @var array<int, int> The text start the tree gives the line of such a run, by line index.
     */
    private array $content = [];

    /**
     * @var list<int> The number of each line that can hold a colon fence or a control comment.
     */
    private array $marked = [];

    /**
     * @var list<\MarkupCarve\Carve\Lint\BlockBounds>
     */
    private array $blocks = [];

    /**
     * @var array<int, array<array{0: string, 1: array<string>}>>
     */
    private array $controls = [];

    public function __construct(private readonly Context $claimed)
    {
    }

    public function read(Document $tree): void
    {
        $this->scan();
        foreach (Linter::children($tree, '') as [$child, $path]) {
            $this->walk($child, $path, 0, false);
        }
        $this->claimed->sourceControls = $this->controls;
        $this->claimed->sourceColonRuns = $this->colonRuns();
    }

    private function scan(): void
    {
        foreach ($this->claimed->lines as $line) {
            $i = $line->number - 1;
            $colons = str_contains($line->text, ':::');
            if ($colons || str_contains($line->text, 'carve-lint-')) {
                $this->marked[] = $line->number;
            }
            if (!$colons) {
                continue;
            }
            $text = rtrim($line->text, " \t");
            $start = strlen(rtrim($text, ':'));
            if (strlen($text) - $start >= 3) {
                $this->runs[$i] = [$line->start + $start, $line->start + strlen($text)];
                $this->runLines[] = $i;
            }
        }
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     * @param int $quotes The quotes around the node.
     * @param bool $inline Whether the node is part of the text of a block.
     */
    private function walk(Node $node, string $path, int $quotes, bool $inline): void
    {
        $pos = Support::pos($node);
        if ($pos !== null && !$this->holdsMarked($pos)) {
            return;
        }
        $type = $node->type()->value;
        // The caption of an image paragraph is a block (C2-W-140).
        $inline = $inline && $type !== NodeType::Caption->value;
        if ($pos !== null) {
            $this->place($node, $type, $pos);
            if (!$inline) {
                $this->blocks[] = $this->bounds($node, $type, $path, $pos, $quotes);
            }
        }
        $inline = $inline || DataModel::holdsInline($type);
        $quotes += $type === NodeType::BlockQuote->value ? 1 : 0;
        foreach (Linter::children($node, $path) as [$child, $childPath]) {
            $this->walk($child, $childPath, $quotes, $inline || str_starts_with($childPath, $path . '/title/'));
        }
    }

    private function holdsMarked(Position $pos): bool
    {
        return ($this->marked[self::firstFrom($this->marked, $pos->startLine)] ?? PHP_INT_MAX) <= $pos->endLine;
    }

    private function place(Node $node, string $type, Position $pos): void
    {
        $control = $node instanceof Comment ? Linter::control($node, $this->claimed) : null;
        if ($control !== null) {
            $this->controls[$pos->startLine][] = $control;
        }
        if (isset(Linter::OPAQUE_LEAVES[$type])) {
            $this->dropRuns($pos);

            return;
        }
        $break = $type === NodeType::SoftBreak->value || $type === NodeType::HardBreak->value;
        if (!$break && !isset(Linter::CONTENT_TYPES[$type])) {
            return;
        }
        $line = ($break ? $pos->endLine : $pos->startLine) - 1;
        if (isset($this->runs[$line])) {
            $at = $break ? $pos->endOffset : $pos->startOffset;
            $this->content[$line] = min($this->content[$line] ?? $at, $at);
        }
    }

    /**
     * Verbatim text holds no colon run.
     */
    private function dropRuns(Position $leaf): void
    {
        $count = count($this->runLines);
        for ($i = self::firstFrom($this->runLines, $leaf->startLine - 1); $i < $count && $this->runLines[$i] < $leaf->endLine; $i++) {
            $line = $this->runLines[$i];
            if (isset($this->runs[$line]) && $this->runs[$line][0] < $leaf->endOffset && $this->runs[$line][1] > $leaf->startOffset) {
                unset($this->runs[$line]);
            }
        }
    }

    private function bounds(Node $node, string $type, string $path, Position $pos, int $quotes): BlockBounds
    {
        $start = $pos->startOffset;
        if (!in_array($type, ColonContainers::TYPES, true)) {
            return new BlockBounds($type, $path, $start, $pos->endOffset, $start);
        }
        $layout = $this->claimed->layout;
        $opener = $type === NodeType::Div->value || DataModel::field($node, 'attrs') !== null
            ? $layout->openerStart($start, $quotes) : $start;

        return new BlockBounds(
            $type,
            $path,
            $start,
            $pos->endOffset,
            $opener,
            $layout->openerText($opener),
            $this->claimed->lines[$pos->startLine - 1],
            $this->claimed->lines[$pos->endLine - 1],
        );
    }

    /**
     * @return array<int, \MarkupCarve\Carve\Lint\ColonRun>
     */
    private function colonRuns(): array
    {
        $runs = [];
        foreach ($this->runs as $i => [$from, $end]) {
            $line = $this->claimed->lines[$i];
            $content = $this->content[$i] ?? null;
            $start = $content !== null && $content >= $line->start && $content <= $line->end ? $content : $line->quoteStart();
            if ($start >= $from && $end - $start >= 3) {
                $runs[$i] = new ColonRun($line->number, $line->start, $start, $end - $start);
            }
        }
        if ($runs !== []) {
            (new ColonContainers($this->claimed))->mark($runs, ColonContainers::ordered($this->blocks));
        }

        return $runs;
    }

    /**
     * The index of the first value from `$from` on.
     *
     * @param list<int> $values Ascending.
     * @param int $from
     */
    private static function firstFrom(array $values, int $from): int
    {
        $low = 0;
        $high = count($values);
        while ($low < $high) {
            $mid = ($low + $high) >> 1;
            if ($values[$mid] < $from) {
                $low = $mid + 1;
            } else {
                $high = $mid;
            }
        }

        return $low;
    }
}
