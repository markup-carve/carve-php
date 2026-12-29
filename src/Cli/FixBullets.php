<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Cli;

use Closure;
use MarkupCarve\Carve\Ast\Enum\CommentForm;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\CodeBlock;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Node\ListItem;
use MarkupCarve\Carve\Ast\Node\ListNode;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\RawBlock;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Ast\Value\Position;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Lint\Support;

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
     * A control comment that turns the rule off: one that names it or names no rule.
     *
     * @var string
     */
    private const CONTROL = '/%% carve-lint-disable(?:-next-line|-line)?(?:[ ,\r]*$|[ ,].*djot-plus-bullet)/m';

    /**
     * The `+` marks in the run of marks at an offset, in source order. One before a comment is none: no finding reports it.
     *
     * @return list<int>
     */
    public function chain(string $source, int $offset): array
    {
        $marks = [];
        $at = $offset;
        while (preg_match('/\G(\[ \]|\S+)[ \t]+(?=\S)/', $source, $parts, 0, $at) === 1 && preg_match(self::MARK, $parts[1]) === 1) {
            if ($parts[1] === '+' && substr_compare($source, '%%', $at + strlen($parts[0]), 2) !== 0) {
                $marks[] = $at;
            }
            $at += strlen($parts[0]);
        }

        return $marks;
    }

    /**
     * The `+` marks at the start of the lines that are code or a comment block, none where a control comment can turn the
     * finding off. A fence that closes only once a mark above
     * it is fixed hides the marks below it, and with many such fences each pass would find only the next one.
     *
     * @return list<int>
     */
    public function hidden(string $source): array
    {
        if (preg_match(self::CONTROL, $source) === 1) {
            return [];
        }
        $marks = [];
        $from = 0;
        foreach ((new NodeWalker(Carve::parse($source)))->all() as $node) {
            $range = $this->verbatim($node);
            // A block starts at its fence, so its first line holds no hidden mark.
            $break = $range === null ? false : strpos($source, "\n", max($from, $range->startOffset));
            while ($break !== false && $break + 1 < $range->endOffset) {
                $from = $break + 1;
                array_push($marks, ...$this->chain($source, $from + strspn($source, " \t", $from)));
                $break = strpos($source, "\n", $from);
            }
        }

        return $marks;
    }

    /**
     * The `+` marks that open no item, but would open a comment block in one.
     *
     * @return list<int>
     */
    public function beforeComments(string $source): array
    {
        preg_match_all('/(?<=^|[ \t])\+(?=[ \t]+%%%)/m', $source, $parts, PREG_OFFSET_CAPTURE);

        return array_column($parts[0], 1);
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
        $written = $this->write($source, $withheld);
        for ($round = 1; $marks !== []; $round++) {
            $open = $this->judge($written, $marks);
            if (count($open) === count($marks)) {
                break;
            }
            if ($round === self::MAX_ROUNDS) {
                $open = $this->withoutFollowing($source, $open, array_keys(array_diff_key($marks, $open)));
            } elseif ($round > self::MAX_ROUNDS) {
                // Only the marks above the first one that just fell out are judged with the marks that are written.
                $first = array_key_first(array_diff_key($marks, $open));
                $marks = array_filter($open, static fn (int $mark): bool => $mark < $first, ARRAY_FILTER_USE_KEY);

                break;
            }
            $marks = $open;
        }
        if ($withheld !== [] && in_array(false, $marks, true)) {
            // A withheld mark can leave a code span open that its item would end.
            $marks = array_filter($marks) + $this->judge($source, $marks);
            ksort($marks);
        }

        return array_keys($marks);
    }

    /**
     * The marks without those between a dropped mark and the next blank line.
     *
     * @param string $source
     * @param array<int, bool> $marks
     * @param list<int> $dropped
     *
     * @return array<int, bool>
     */
    private function withoutFollowing(string $source, array $marks, array $dropped): array
    {
        $offsets = array_keys($marks);
        $end = -1;
        foreach ($dropped as $mark) {
            if ($mark < $end) {
                continue;
            }
            $blank = preg_match('/\n[ \t\r>]*\n/', $source, $parts, PREG_OFFSET_CAPTURE, $mark) === 1;
            $end = $blank ? $parts[0][1] : strlen($source);
            for ($at = $this->firstFrom($offsets, $mark); ($offsets[$at] ?? $end) < $end; $at++) {
                unset($marks[$offsets[$at]]);
            }
        }

        return $marks;
    }

    /**
     * The marks that open an item, and that a finding reports or would report once the marks above are written.
     *
     * @param string $source
     * @param array<int, bool> $marks
     *
     * @return array<int, bool>
     */
    private function judge(string $source, array $marks): array
    {
        $changed = $this->write($source, array_keys($marks));
        $document = Carve::parse($changed);
        $items = $this->items($document);
        $ends = $this->textEnds($document, strlen($changed));
        $texts = $this->listsBelow($document, $this->takesLinesIn(...));
        $rows = $this->rows($changed, array_keys($marks), $document);

        return array_filter(
            array_diff_key($marks, $rows),
            fn (bool $reported, int $mark): bool => isset($items[$mark])
                && ($reported || $this->isFree($changed, $mark, $ends, $texts[$mark] ?? null)),
            ARRAY_FILTER_USE_BOTH,
        );
    }

    /**
     * The marks that continue a table above them where they stay `+`.
     *
     * @param string $source
     * @param list<int> $marks
     * @param \MarkupCarve\Carve\Ast\Node\Document $document The parsed source.
     *
     * @return array<int, true>
     */
    private function rows(string $source, array $marks, Document $document): array
    {
        $candidates = $this->rowCandidates($source, $marks, $document);
        foreach ($candidates as $mark) {
            $source[$mark] = '+';
        }
        $rows = [];
        foreach ($candidates === [] ? [] : $this->tables(Carve::parse($source)) as $table) {
            for ($at = $this->firstFrom($candidates, $table->startOffset); ($candidates[$at] ?? PHP_INT_MAX) < $table->endOffset; $at++) {
                $rows[$candidates[$at]] = true;
            }
        }

        return $rows;
    }

    /**
     * The marks on the lines of a list right below a table, up to its first other line.
     *
     * @param string $source
     * @param list<int> $marks
     * @param \MarkupCarve\Carve\Ast\Node\Document $document
     *
     * @return list<int>
     */
    private function rowCandidates(string $source, array $marks, Document $document): array
    {
        $lines = [];
        foreach ($this->tables($document) as $table) {
            $lines[$this->lineEnd($source, $table->endOffset - 1)] = true;
        }
        $lists = $lines === [] ? [] : $this->lists($document);
        $starts = $lists === [] ? [] : $this->listsBelow($document, static fn (Node $node): bool => $node instanceof Table);
        $candidates = $rows = [];
        foreach ($lists === [] ? [] : $marks as $mark) {
            $end = $this->lineEnd($source, $mark);
            if (isset($rows[$end])) {
                $candidates[] = $mark;

                continue;
            }
            $above = $this->endAbove($source, $mark) ?? -1;
            $text = $this->textEndAbove($source, $mark) ?? -1;
            $list = $lists[$mark] ?? -1;
            $below = isset($starts[$mark]) ? isset($lines[$above]) || isset($lines[$text]) : ($rows[$text] ?? null) === $list;
            if ($below && strcspn($source, '|', $mark, $end - $mark) < $end - $mark) {
                $candidates[] = $mark;
                $rows[$end] = $list;
            }
        }

        return $candidates;
    }

    /**
     * The start of the list of each item, by the offset of its marker.
     *
     * @return array<int, int>
     */
    private function lists(Document $document): array
    {
        $lists = [];
        foreach ((new NodeWalker($document))->all() as $node) {
            if (!$node instanceof ListNode || $node->pos === null) {
                continue;
            }
            foreach ($node->children as $item) {
                if ($item instanceof ListItem && $item->pos !== null) {
                    $lists[$item->pos->startOffset] = $node->pos->startOffset;
                }
            }
        }

        return $lists;
    }

    /**
     * The offsets of the matching blocks by the start of the list that follows each in the same container, also behind comments.
     *
     * @param \MarkupCarve\Carve\Ast\Node\Document $document
     * @param \Closure(\MarkupCarve\Carve\Ast\Node): bool $matches
     *
     * @return array<int, int>
     */
    private function listsBelow(Document $document, Closure $matches): array
    {
        $starts = [];
        $walker = new NodeWalker($document);
        foreach ($walker->all() as $node) {
            $above = null;
            foreach ($walker->children($node) as $child) {
                if ($child instanceof ListNode && $above !== null && $child->pos !== null) {
                    $starts[$child->pos->startOffset] = $above;
                }
                if (!$child instanceof Comment) {
                    $above = $matches($child) ? Support::pos($child)?->startOffset : null;
                }
            }
        }

        return $starts;
    }

    /**
     * Whether an indented `+` line right below the block goes on with its text. A `-` line there opens a list in an item.
     */
    private function takesLinesIn(Node $node): bool
    {
        return $node instanceof Heading || ($node->caption ?? null) !== null;
    }

    private function lineEnd(string $source, int $offset): int
    {
        return $offset + strcspn($source, "\n", $offset);
    }

    /**
     * The index of the first mark at or behind an offset.
     *
     * @param list<int> $marks
     * @param int $offset
     */
    private function firstFrom(array $marks, int $offset): int
    {
        $low = 0;
        $high = count($marks);
        while ($low < $high) {
            $middle = intdiv($low + $high, 2);
            if ($marks[$middle] < $offset) {
                $low = $middle + 1;
            } else {
                $high = $middle;
            }
        }

        return $low;
    }

    /**
     * @return list<\MarkupCarve\Carve\Ast\Value\Position>
     */
    private function tables(Document $document): array
    {
        $tables = [];
        foreach ((new NodeWalker($document))->all() as $node) {
            if ($node instanceof Table && $node->pos !== null) {
                $tables[] = $node->pos;
            }
        }

        return $tables;
    }

    /**
     * Where the line above an offset ends that is no line comment.
     */
    private function textEndAbove(string $source, int $offset): ?int
    {
        $end = $this->endAbove($source, $offset);
        while ($end !== null) {
            $before = $this->endAbove($source, $end);
            if (preg_match('/\G[ \t>]*%%(?!%)/', $source, $parts, 0, $before === null ? 0 : $before + 1) !== 1) {
                break;
            }
            $end = $before;
        }

        return $end;
    }

    /**
     * @param string $source
     * @param list<int> $marks
     */
    private function write(string $source, array $marks): string
    {
        foreach ($marks as $mark) {
            $source[$mark] = '-';
        }

        return $source;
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
     * The ends of the blocks of text: false where a code span or a comment can be open there, true for other paragraphs and
     * for code and block comments.
     *
     * @return array<int, bool> By offset.
     */
    private function textEnds(Document $document, int $length): array
    {
        $nodes = (new NodeWalker($document))->all();
        $openers = str_repeat(' ', $length);
        foreach ($nodes as $node) {
            if ($node instanceof Text && $node->pos !== null && preg_match('/`|\{%/', $node->value) === 1) {
                $openers[$node->pos->startOffset] = '`';
            }
        }
        $ends = [];
        foreach ($nodes as $node) {
            $inline = $node instanceof Paragraph || $node instanceof Heading;
            $range = $inline ? $node->pos : $this->verbatim($node);
            if ($range === null) {
                continue;
            }
            $size = $range->endOffset - $range->startOffset;
            if ($inline && strcspn($openers, '`', $range->startOffset, $size) < $size) {
                $ends[$range->endOffset] = false;
            } elseif (!$node instanceof Heading) {
                $ends[$range->endOffset] ??= true;
            }
        }

        return $ends;
    }

    private function verbatim(Node $node): ?Position
    {
        if ($node instanceof Comment) {
            return $node->form === CommentForm::Block ? $node->pos : null;
        }

        return $node instanceof CodeBlock || $node instanceof RawBlock ? $node->pos : null;
    }

    /**
     * Whether no text above takes the line of the mark in: a code span or comment that is open there, or a table.
     *
     * @param string $source
     * @param int $mark
     * @param array<int, bool> $ends
     * @param int|null $block Where the heading or the block with a caption starts that the list of the mark follows.
     */
    private function isFree(string $source, int $mark, array $ends, ?int $block): bool
    {
        $end = $this->textEndAbove($source, $mark);
        if ($end === null) {
            return true;
        }
        $before = $this->endAbove($source, $end);
        $above = substr($source, $before === null ? 0 : $before + 1, $end - ($before === null ? 0 : $before + 1));
        if ($block !== null && trim($above, " \t\r>") !== '' && $this->column($source, $block) !== $this->column($source, $mark)) {
            return false;
        }
        $text = $ends[$end] ?? $ends[$end + 1] ?? $ends[$end - 1] ?? null;
        // A table or a caption can go on behind a line comment.
        $size = $this->lineEnd($source, $mark) - $mark;
        $strict = $end !== $this->endAbove($source, $mark) || strcspn($source, '|', $mark, $size) < $size;

        return trim($above) === '' || ($strict ? $text === true : $text !== false);
    }

    private function column(string $source, int $offset): int
    {
        return $offset - ($this->endAbove($source, $offset) ?? -1);
    }

    /**
     * Where the line above an offset ends.
     */
    private function endAbove(string $source, int $offset): ?int
    {
        $end = $offset === 0 ? false : strrpos($source, "\n", $offset - 1 - strlen($source));

        return $end === false ? null : $end;
    }
}
