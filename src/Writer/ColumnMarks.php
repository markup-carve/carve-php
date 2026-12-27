<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Enum\TableCellSpan;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\CellParagraph;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\TableCell;
use MarkupCarve\Carve\Ast\Node\TableRow;
use MarkupCarve\Carve\Ast\Node\Text;

/**
 * C2-W-117: which `<` marks of a written table row its source lost. A cell that joins others holds each `<` it took in as
 * text, so the source has the marks of the row in either form and in the same order.
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 *
 * @internal
 */
final readonly class ColumnMarks
{
    /**
     * A `<` that stands alone between pipes or the ends of a text. A head row has `|= <`.
     *
     * @var string
     */
    private const HELD_MARK = '/(?:\||\A)=?[ \t]*\\\\?<[ \t]*(?=\\\\?\||\z)/';

    private ReadonlyInput $input;

    private NodeRead $read;

    public function __construct()
    {
        $this->input = new ReadonlyInput(kinds: true, positions: false, nodeIds: false);
        $this->read = new NodeRead();
    }

    /**
     * The marks of `$row` that its source `$read` lost.
     *
     * @return array<\MarkupCarve\Carve\Writer\LostColumnMark>
     */
    public function lost(RowLayout $layout, TableRow $row, TableRow $read): array
    {
        if ($layout->columnSpans === []) {
            return [];
        }
        $standing = $this->standing($layout, $row, $read);
        $lost = [];
        foreach ($layout->columnSpans as $at => $marks) {
            foreach ($marks as $step => $mark) {
                if (!isset($standing[$layout->places[$at] + 1 + $step])) {
                    $lost[] = new LostColumnMark($at, $mark);
                }
            }
        }

        return $lost;
    }

    /**
     * The places of the marks of the written row that are marks in its source too. The content of a cell can lose marks in
     * the source, so a mark can have more than one place in the source. It stands where all of them do.
     *
     * @return array<int, true>
     */
    private function standing(RowLayout $layout, TableRow $row, TableRow $read): array
    {
        $cells = $read->children;
        $standsBefore = $this->standsBefore($cells);
        $content = $this->writtenContent($layout, $row);
        $marksLeft = count($layout->columnMarks);
        $contentLeft = array_sum($content);
        $marks = 0;
        $others = 0;
        $standing = [];
        for ($place = 0; $place < $layout->width; $place++) {
            $others += $content[$place] ?? 0;
            $contentLeft -= $content[$place] ?? 0;
            if (!isset($layout->columnMarks[$place])) {
                continue;
            }
            $marksLeft--;
            $last = count($standsBefore) - 2 - $marksLeft;
            $from = max($marks, $last - $contentLeft);
            $to = min($marks + $others, $last);
            $marks++;
            // A row that the writer gave copies of its marks has more than its cells can give. There the place in the row counts.
            $stands = $from > $to
                ? count($cells) === $layout->width && $this->isMark($cells[$place])
                : $standsBefore[$to + 1] - $standsBefore[$from] === $to - $from + 1;
            if ($stands) {
                $standing[$place] = true;
            }
        }

        return $standing;
    }

    /**
     * How many of the first marks of a source row stand, for each number of them. The others are in the content of a cell.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $cells
     *
     * @return non-empty-array<int, int>
     */
    private function standsBefore(array $cells): array
    {
        $count = 0;
        $before = [0];
        foreach ($cells as $cell) {
            if ($this->isMark($cell)) {
                $before[] = ++$count;

                continue;
            }
            for ($held = $this->contentMarks($cell); $held > 0; $held--) {
                $before[] = $count;
            }
        }

        return $before;
    }

    /**
     * The number of marks that the content of each supplied cell holds, by its place in the written row.
     *
     * @return array<int, int>
     */
    private function writtenContent(RowLayout $layout, TableRow $row): array
    {
        $content = [];
        foreach ($layout->places as $at => $place) {
            $cell = $row->children[$at] ?? null;
            $content[$place] = $cell === null ? 0 : $this->contentMarks($cell);
        }

        return $content;
    }

    private function isMark(Node $cell): bool
    {
        return $cell instanceof TableCell && $cell->span === TableCellSpan::Colspan;
    }

    /**
     * A joined cell has its pipes in the same value as its marks. Beside a pipe of another node, only a text of the cell
     * itself can be a mark.
     */
    private function contentMarks(Node $cell): int
    {
        if ($cell instanceof TableCell && $cell->span !== null) {
            return 0;
        }
        $content = $this->read->childList($cell)[0] ?? null;
        $texts = $content instanceof CellParagraph ? $this->texts($content) : [];
        $marks = [
            ...array_filter($this->values($cell), static fn (string $value): bool => str_contains($value, '|')),
            ...array_filter($texts, static fn (string $value): bool => !str_contains($value, '|')),
        ];
        $count = 0;
        foreach ($marks as $value) {
            $count += str_contains($value, '<') ? (int)preg_match_all(self::HELD_MARK, $value) : 0;
        }

        return $count;
    }

    /**
     * The strings that `$node` and the nodes in it hold.
     *
     * @return array<string>
     */
    private function values(Node $node): array
    {
        $values = [...$this->texts($node), ...$this->strings($this->input->fields($node))];
        foreach ($this->read->childList($node) as $child) {
            if (!$child instanceof Text && !$child instanceof SoftBreak) {
                array_push($values, ...$this->values($child));
            }
        }

        return $values;
    }

    /**
     * @param array<DecodedValue> $fields
     *
     * @return array<string>
     */
    private function strings(array $fields): array
    {
        $strings = [];
        foreach ($fields as $value) {
            if (is_string($value)) {
                $strings[] = $value;
            } elseif (is_array($value)) {
                array_push($strings, ...$this->strings($value));
            }
        }

        return $strings;
    }

    /**
     * The texts among the children of `$node`. A source reads back a run of them, and a soft break in a cell, as one text.
     *
     * @return array<string>
     */
    private function texts(Node $node): array
    {
        $texts = [];
        $run = null;
        foreach ($this->read->childList($node) as $child) {
            if ($child instanceof Text || $child instanceof SoftBreak) {
                $run .= $child instanceof Text ? $child->value : ' ';
            } elseif ($run !== null) {
                $texts[] = $run;
                $run = null;
            }
        }

        return $run === null ? $texts : [...$texts, $run];
    }
}
