<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Cli;

use MarkupCarve\Carve\Ast\Enum\CommentForm;
use MarkupCarve\Carve\Ast\Node\Caption;
use MarkupCarve\Carve\Ast\Node\CodeBlock;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\ListItem;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\RawBlock;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Carve;

/**
 * The `+` marks that open a list item once they are written as `-`. All marks of a pass are judged together: a mark can
 * turn a later line into code.
 *
 * @internal
 */
final class FixBullets
{
    /**
     * @var int
     */
    private const MAX_ROUNDS = 10;

    /**
     * What can stand between two marks of one line: another mark, a quote sign or a task box.
     *
     * @var string
     */
    private const MARK = '/^(?:[-+*>:.]|\[.\]|\(?[^\s()]+[.)])$/';

    /**
     * The `+` marks in the run of marks at an offset, in source order.
     *
     * @return list<int>
     */
    public function chain(string $source, int $offset): array
    {
        $marks = [];
        $at = $offset;
        while (preg_match('/\G(\[ \]|\S+)[ \t]+(?=\S)/', $source, $parts, 0, $at) === 1 && preg_match(self::MARK, $parts[1]) === 1) {
            if ($parts[1] === '+') {
                $marks[] = $at;
            }
            $at += strlen($parts[0]);
        }

        return $marks;
    }

    /**
     * The `+` marks at the start of any line, reported or not. A fence that closes only once a mark above it is fixed
     * hides the marks below it, and with many such fences each pass would find only the next one.
     *
     * @return list<int>
     */
    public function candidates(string $source): array
    {
        $marks = [];
        for ($line = 0; $line !== null; $line = $break === false ? null : $break + 1) {
            array_push($marks, ...$this->chain($source, $line + strspn($source, " \t", $line)));
            $break = strpos($source, "\n", $line);
        }

        return $marks;
    }

    /**
     * The marks that open an item where all of them are written. The withheld ones are written too, so that a line stays
     * which one of them would turn into code.
     *
     * @param string $source
     * @param array<int, bool> $marks Whether a finding reports the mark, by offset in source order.
     * @param list<int> $withheld Marks that stay, though they can open an item.
     *
     * @return list<int>
     */
    public function opening(string $source, array $marks, array $withheld): array
    {
        foreach ($withheld as $mark) {
            $source[$mark] = '-';
        }
        for ($round = 0; $marks !== [] && $round < self::MAX_ROUNDS; $round++) {
            $changed = $source;
            foreach ($marks as $mark => $reported) {
                $changed[$mark] = '-';
            }
            $document = Carve::parse($changed);
            $items = $this->items($document);
            $ends = $this->textEnds($document);
            $open = [];
            foreach ($marks as $mark => $reported) {
                if (isset($items[$mark]) && ($reported || $this->isBelowText($source, $mark, $ends))) {
                    $open[$mark] = $reported;
                }
            }
            if (count($open) === count($marks)) {
                break;
            }
            $marks = $open;
        }

        return array_keys($marks);
    }

    /**
     * The sites of the marks that open no item in the source.
     *
     * @param string $source
     * @param array<int, string> $marks The site key of each mark, by offset.
     *
     * @return array<int, string>
     */
    public function closed(string $source, array $marks): array
    {
        return $marks === [] ? [] : array_diff_key($marks, $this->items(Carve::parse($source)));
    }

    /**
     * @return array<int, true> By the offset of the marker.
     */
    private function items(Document $document): array
    {
        $items = [];
        foreach ((new NodeWalker($document))->all() as $node) {
            if ($node instanceof ListItem && $node->pos !== null && $node->pos->file === null) {
                $items[$node->pos->startOffset] = true;
            }
        }

        return $items;
    }

    /**
     * Where a paragraph, code or a block comment ends. Below another block, as a table, a `+` line can belong to that
     * block, also with line comments between.
     *
     * @return array<int, bool> By offset; false for the end of a caption.
     */
    private function textEnds(Document $document): array
    {
        $ends = [];
        foreach ((new NodeWalker($document))->all() as $node) {
            if ($node instanceof Caption && $node->pos !== null) {
                $ends[$node->pos->endOffset] = false;
            } elseif ($node instanceof Paragraph || $node instanceof CodeBlock || $node instanceof RawBlock || $node instanceof Comment) {
                if ($node->pos !== null && (!$node instanceof Comment || $node->form === CommentForm::Block)) {
                    $ends[$node->pos->endOffset] ??= true;
                }
            }
        }

        return $ends;
    }

    /**
     * Whether the line above the mark is blank or the end of a text.
     *
     * @param string $source
     * @param int $mark
     * @param array<int, bool> $ends
     */
    private function isBelowText(string $source, int $mark, array $ends): bool
    {
        $break = strrpos($source, "\n", $mark - strlen($source));
        if ($break === false) {
            return true;
        }
        $before = $break > 0 ? strrpos($source, "\n", $break - 1 - strlen($source)) : false;
        $above = substr($source, $before === false ? 0 : $before + 1, $break - ($before === false ? 0 : $before + 1));

        return trim($above) === '' || ($ends[$break] ?? $ends[$break + 1] ?? $ends[$break - 1] ?? false);
    }
}
