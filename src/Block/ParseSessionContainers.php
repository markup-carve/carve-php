<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Block;

use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Utf8;
use function count;

/**
 * Operations of one parse session.
 *
 * @internal
 */
trait ParseSessionContainers
{
    private function newList(int $j, int $c): Frame
    {
        $m = new Marker(false);
        $m->key = $m->char = $this->source[$j];
        $m->end = $j + 1;
        $m->box = $m->content = $j + 2;
        $list = new Frame(Frame::LIST, $j);
        $list->key = $m->key;
        $list->markerCol = $c - $this->base;
        $list->marker = $m;
        $list->end = $m->end;
        $this->push($list);

        return $list;
    }

    /**
     * An empty line with no opaque leaf open: it passes every container but a quote (C2-B-009, C2-B-031).
     *
     * @return void
     */
    private function emptyLine(): void
    {
        $n = count($this->stack);
        $owner = 0;
        for ($k = 1; $k < $n && $this->stack[$k]->kind !== Frame::QUOTE; $k++) {
            $owner = $k;
        }
        $this->blankLine($owner);
    }

    /**
     * Walks the open containers outside-in and consumes their prefixes (C2-B-008, C2-B-025).
     * Returns the index of the innermost container that owns the line.
     *
     * @return int
     */
    private function matchContainers(): int
    {
        $n = count($this->stack);
        $owner = 0;
        $this->stripI = -1;
        // The end of the space run at the line position, kept across containers so deep nesting reads it once.
        $spaces = -1;
        $from = 1;
        if ($this->virtual && $this->region !== null) {
            $owner = $from = $this->region->host;
            $from++;
            $this->virtualPrefix();
        }
        for ($k = $from; $k < $n; $k++) {
            $f = $this->stack[$k];
            $kind = $f->kind;
            if ($kind === Frame::LIST || $kind === Frame::DLIST) {
                continue;
            }
            if ($kind === Frame::QUOTE) {
                if (!$this->matchQuote()) {
                    break;
                }
                // C2-B-029: an item before this quote is not the fence's direct container.
                $this->stripI = -1;
            } elseif ($kind !== Frame::DIV) {
                $j = $this->i;
                $c = $this->col;
                if ($spaces < $j) {
                    $spaces = $j + strspn($this->source, ' ', $j, $this->le - $j);
                }
                $c += $spaces - $j;
                $j = $spaces;
                if ($j < $this->le && $this->source[$j] === "\t") {
                    $this->skipWs($j, $c);
                }
                // C2-B-009: a blank line belongs to no container.
                if ($j < $this->le && $c - $this->base <= $f->markerCol) {
                    break;
                }
                $this->stripI = $this->i;
                $this->stripCol = $this->col;
                $need = $f->contentCol + $this->base - $this->col;
                if ($need > 0 && $need <= $spaces - $this->i) {
                    $this->i += $need;
                    $this->col += $need;
                } else {
                    $this->stripTo($f->contentCol, $spaces);
                }
            }
            $owner = $k;
        }

        return $owner;
    }

    /**
     * C2-B-031: `>` followed by a space or the end of the line.
     *
     * @return bool
     */
    private function matchQuote(): bool
    {
        $j = $this->i;
        $c = $this->col;
        $w = strspn($this->source, ' ', $j, $this->le - $j);
        $j += $w;
        $c += $w;
        if ($j < $this->le && $this->source[$j] === "\t") {
            $this->skipWs($j, $c);
        }
        if ($j < $this->le && $this->source[$j] === '>' && ($j + 1 === $this->le || $this->source[$j + 1] === ' ')) {
            $j++;
            $c++;
            if ($j < $this->le) {
                $j++;
                $c++;
            }
            $this->i = $j;
            $this->col = $c;
            $this->base = $c;

            return true;
        }

        return false;
    }

    /**
     * C2-B-004, C2-B-005: a tab advances to the next multiple of the tab stop, counted from the line start.
     *
     * @param int $j
     * @param int $c
     *
     * @return void
     */
    private function skipWs(int &$j, int &$c): void
    {
        $s = $this->source;
        $le = $this->le;
        $n = strspn($s, ' ', $j, $le - $j);
        $j += $n;
        $c += $n;
        while ($j < $le) {
            $ch = $s[$j];
            if ($ch === ' ') {
                $c++;
            } elseif ($ch === "\t") {
                $c += Tables::TAB_STOP - ($c % Tables::TAB_STOP);
            } else {
                return;
            }
            $j++;
        }
    }

    /**
     * C2-B-003, C2-B-004, C2-B-218: the column of `$to` where `$from` stands at `$column`: a tab moves to the next multiple
     * of 4, a code point or a replaced ill-formed sequence by one.
     *
     * @param string $s
     * @param int $from
     * @param int $to
     * @param int $column
     *
     * @return int
     */
    private static function columnBehind(string $s, int $from, int $to, int $column): int
    {
        for ($at = $from; $at < $to;) {
            $column = $s[$at] === "\t" ? $column + 4 - $column % 4 : $column + 1;
            $at += Utf8::unitLength($s, $at);
        }

        return $column;
    }

    /**
     * C2-B-007, C2-B-027: strips whole whitespace characters up to a relative column.
     *
     * @param int $target
     * @param int $spaces The end of the space run that holds the position, or -1 to read it.
     *
     * @return void
     */
    private function stripTo(int $target, int $spaces = -1): void
    {
        $s = $this->source;
        $target += $this->base;
        if ($this->col < $target) {
            $run = $spaces >= $this->i ? $spaces - $this->i : strspn($s, ' ', $this->i, $this->le - $this->i);
            $n = min($target - $this->col, $run);
            $this->i += $n;
            $this->col += $n;
        }
        while ($this->i < $this->le && $this->col < $target) {
            $ch = $s[$this->i];
            if ($ch === ' ') {
                $next = $this->col + 1;
            } elseif ($ch === "\t") {
                $next = $this->col + Tables::TAB_STOP - ($this->col % Tables::TAB_STOP);
                if ($next > $target) {
                    return;
                }
            } else {
                return;
            }
            $this->col = $next;
            $this->i++;
        }
    }

    /**
     * @param int $j
     *
     * @return int
     */
    private function trimEnd(int $j): int
    {
        return LineShapes::trimEnd($this->source, $j, $this->le);
    }

    /**
     * A blank line (C2-B-009, C2-B-013, C2-B-032, C2-B-192).
     *
     * @param int $owner
     *
     * @return void
     */
    private function blankLine(int $owner): void
    {
        $this->closeLeaf();
        $this->flushPending();
        // C2-B-051, C2-B-080: blank lines do not end a list or a description list.
        while (
            isset($this->stack[$owner + 1])
            && ($this->stack[$owner + 1]->kind === Frame::LIST || $this->stack[$owner + 1]->kind === Frame::DLIST)
        ) {
            $owner++;
        }
        $this->closeTo($owner);
        $this->blank++;
        $this->closed = null;
    }

    /**
     * C2-B-137, C2-B-138: a comment-only line is skipped by ownership; its comment goes to the open
     * leaf, or else to the innermost open container.
     *
     * @param int $j
     *
     * @return void
     */
    private function commentLine(int $j): void
    {
        $leaf = $this->leaf;
        $end = $this->trimEnd($j);
        if ($leaf !== null) {
            $kind = $leaf->kind;
            if ($kind === Frame::PARAGRAPH || $kind === Frame::TERM || $kind === Frame::CAPTION || $kind === Frame::HEADING) {
                $this->append($leaf, $j);

                return;
            }
            if ($kind === Frame::TABLE) {
                $item = new TableItem(false, $j, $this->le);
                $item->value = $this->commentValue($j, $end);
                $leaf->rows[] = $item;
                $leaf->end = $this->le;

                return;
            }
            // C2-B-083, C2-B-084: a comment-only line ends an open definition too.
            $this->closeLeaf();
        }
        $this->emitComment($j, $end);
    }

    /**
     * C2-A-074: the text after `%%` without one space and without trailing spaces and tabs.
     *
     * @param int $j
     * @param int $end
     *
     * @return string
     */
    private function commentValue(int $j, int $end): string
    {
        $k = $j + 2;
        if ($k < $end && $this->source[$k] === ' ') {
            $k++;
        }

        return substr($this->source, $k, $end - $k);
    }

    /**
     * @param int $j
     * @param int $end
     *
     * @return void
     */
    private function emitComment(int $j, int $end): void
    {
        $f = new Frame(Frame::COMMENT_LINE, $j);
        $f->end = $this->le;
        $f->value = $this->commentValue($j, $end);
        $parent = $this->stack[count($this->stack) - 1];
        if ($f->end > $parent->end) {
            $parent->end = $f->end;
        }
        $this->sink->leaf($f, $parent);
    }

    /**
     * @param \MarkupCarve\Carve\Block\Frame $leaf
     * @param int $j
     *
     * @return void
     */
    private function append(Frame $leaf, int $j): void
    {
        $leaf->spans[] = $j;
        $leaf->spans[] = $leaf->end = $this->le;
    }

    /**
     * Whether a line that is not blank continues the open leaf (C2-B-012, C2-B-154, C2-B-170).
     *
     * @param \MarkupCarve\Carve\Block\Frame $leaf
     * @param int $owner
     * @param int $top
     * @param int $j
     * @param int $c
     *
     * @return bool
     */
    private function continues(Frame $leaf, int $owner, int $top, int $j, int $c): bool
    {
        $kind = $leaf->kind;
        if ($kind === Frame::PARAGRAPH) {
            if ($this->interrupts($leaf, $owner, $j, $c)) {
                return false;
            }
            $this->append($leaf, $j);
            $leaf->n++;

            return true;
        }
        if (isset(self::LABELS[$kind])) {
            if (!$this->holdsLine($leaf, $owner, $c) || $this->interrupts($leaf, $owner, $j, $c)) {
                return false;
            }
            $this->append($leaf, $j);
            $leaf->n++;

            return true;
        }
        if ($kind === Frame::TABLE && $owner === $top) {
            return $this->tableLine($leaf, $j);
        }
        if (($kind === Frame::LINK_DEF || $kind === Frame::ABBR_DEF) && $top === 0 && $j > $this->ls) {
            return $this->definitionLine($leaf, $owner, $j, $c);
        }

        return false;
    }

    /**
     * C2-B-234: a heading, a caption and a term hold only owned lines indented past their marker.
     */
    private function holdsLine(Frame $label, int $owner, int $c): bool
    {
        $top = count($this->stack) - 1;

        // A term's frame is its description list, which ownership skips.
        return $owner === ($label->kind === Frame::TERM ? $top - 1 : $top) && $c - $this->base > $label->markerCol;
    }

    /**
     * C2-B-083, C2-B-084: an indented line below a link definition that holds exactly the rest of its tail, or an
     * indented text line below an abbreviation definition.
     *
     * @param \MarkupCarve\Carve\Block\Frame $def
     * @param int $owner
     * @param int $j
     * @param int $c
     *
     * @return bool
     */
    private function definitionLine(Frame $def, int $owner, int $j, int $c): bool
    {
        $end = $this->trimEnd($j);
        if ($def->kind === Frame::ABBR_DEF) {
            // The lines that end a heading continuation end the expansion too.
            if ($this->interrupts($def, $owner, $j, $c)) {
                return false;
            }
            $def->href .= ' ' . substr($this->source, $j, $end - $j);
            $def->end = $this->le;

            return true;
        }
        if ($def->n === 2) {
            return false;
        }
        $tail = LineShapes::linkDefTail($this->source, $j, $end, $def->n === 0);
        if ($tail === null) {
            return false;
        }
        if (isset($tail['tooltip'])) {
            $def->tooltip = $tail['tooltip'];
        }
        if (isset($tail['attrs'])) {
            $def->attrs ??= new Attrs();
            $def->attrs->merge($tail['attrs']);
        }
        // A title alone leaves the attribute block for the line below.
        $def->n = isset($tail['attrs']) ? 2 : 1;
        $def->end = $this->le;

        return true;
    }

    /**
     * A row or a continuation row of an open table (C2-B-166, C2-B-175).
     *
     * @param \MarkupCarve\Carve\Block\Frame $table
     * @param int $j
     *
     * @return bool
     */
    private function tableLine(Frame $table, int $j): bool
    {
        $ch = $this->source[$j];
        if ($ch !== '|' && $ch !== '+') {
            return false;
        }
        $split = TableBuilder::split($this->source, $j, $this->le);
        if ($split === null) {
            return false;
        }
        if ($ch === '|') {
            $this->addRow($table, $j, $split);

            return true;
        }
        if ($this->source[$this->trimEnd($j) - 1] !== '|') {
            return false;
        }
        for ($k = count($table->rows) - 1; $k >= 0; $k--) {
            if ($table->rows[$k]->isRow) {
                $table->rows[$k]->cont[] = TableBuilder::fragments($this->source, $j, $split['seps']);
                $table->rows[$k]->contSlots[] = array_map(static fn (int $p): int => $p + 1, [$j, ...$split['seps']]);
                $table->rows[$k]->continuationEnd = $this->le;

                break;
            }
        }
        $table->end = $this->le;

        return true;
    }

    /**
     * @param \MarkupCarve\Carve\Block\Frame $table
     * @param int $j
     * @param array{seps: array<int>, end: int, attrs: \MarkupCarve\Carve\Attrs|null, comment: int|null} $split
     *
     * @return void
     */
    private function addRow(Frame $table, int $j, array $split): void
    {
        $row = new TableItem(true, $j, $split['end']);
        $row->cells = TableBuilder::cells($this->source, $j, $split['seps']);
        $row->attrs = $split['attrs'];
        $table->rows[] = $row;
        if ($split['comment'] !== null) {
            $comment = new TableItem(false, $split['end'], $this->le);
            $comment->value = $this->commentValue($split['comment'], $this->trimEnd($j));
            $table->rows[] = $comment;
        }
        $table->end = $this->le;
    }

    /**
     * The six interrupters (C2-B-014 to C2-B-023, C2-B-200), tested in the context of the owner.
     *
     * @param \MarkupCarve\Carve\Block\Frame $leaf
     * @param int $owner
     * @param int $j
     * @param int $c
     *
     * @return bool
     */
    private function interrupts(Frame $leaf, int $owner, int $j, int $c): bool
    {
        $s = $this->source;
        $ch = $s[$j];
        if ($ch === '`' || $ch === ':' || $ch === '%') {
            $div = $ch === ':' ? LineShapes::div($s, $j, $this->le) : null;
            if ($div !== null && $div->bare) {
                $owned = $this->stack[$owner] ?? null;
                if ($owned !== null && $owned->kind === Frame::DIV && $owned->level <= $div->run) {
                    return true;
                }
            }
            if (
                ($ch !== ':' || $this->depth + 1 <= Tables::BLOCK_DEPTH)
                && LineShapes::isFenceLine($s, $j, $this->le)
            ) {
                return true;
            }
        }
        if ($ch === '|') {
            return TableBuilder::split($s, $j, $this->le) !== null;
        }
        if ($ch === '*' && LineShapes::isThematic($s, $j, $this->le)) {
            return true;
        }
        if ($ch === '^') {
            return $this->captionInterrupts($leaf, $owner, $j);
        }
        if ($ch === ':') {
            return $this->descInterrupts($owner, $j, $c);
        }
        if (($ch === '[' || $ch === '*') && $j === $this->ls && $owner === 0 && $this->definitionOpen() && $this->isDefinition($j)) {
            return true;
        }
        // Only a marker below a list, or inside an item, a description or a footnote can interrupt.
        $kind = $this->stack[$owner]->kind;
        if (!isset($this->stack[$owner + 1]) && $kind !== Frame::ITEM && $kind !== Frame::DESC && $kind !== Frame::FOOTNOTE) {
            return false;
        }
        $marker = $this->marker($j);
        if ($marker === null) {
            return false;
        }

        return $this->listInterrupts($marker, $owner, $c);
    }

    /**
     * The list marker at `$j` of the current line, read once per offset.
     *
     * @param int $j
     *
     * @return \MarkupCarve\Carve\Block\Marker|null
     */
}
