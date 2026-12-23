<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Block;

use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Utf8;
use function count;

/**
 * Operations of one parse session.
 *
 * @internal
 */
trait ParseSessionMarkers
{
    private function marker(int $j): ?Marker
    {
        if ($this->markerAt !== $j) {
            $this->markerAt = $j;
            $this->markerRead = Markers::quickReject($this->source, $j, $this->le) ? null : Markers::read($this->source, $j, $this->le);
        }

        return $this->markerRead;
    }

    /**
     * @return bool
     */
    private function definitionOpen(): bool
    {
        return isset($this->stack[1]) && $this->stack[1]->kind === Frame::FOOTNOTE;
    }

    /**
     * @param int $j
     *
     * @return bool
     */
    private function isDefinition(int $j): bool
    {
        $s = $this->source;
        if ($s[$j] === '*') {
            return LineShapes::abbreviationDef($s, $j, $this->le) !== null;
        }

        return LineShapes::footnoteDef($s, $j, $this->le) !== null || LineShapes::linkDef($s, $j, $this->le) !== null;
    }

    private function canAppendItem(Frame $candidate, Marker $marker): bool
    {
        return $candidate->kind === Frame::LIST && $this->blank < Tables::LIST_END_BLANK_LINES
            && $candidate->marker !== null && Markers::matches($candidate->marker, $marker);
    }

    /**
     * C2-B-015, C2-B-020 to C2-B-022, C2-B-056.
     *
     * @param \MarkupCarve\Carve\Block\Marker $marker
     * @param int $owner
     * @param int $c
     *
     * @return bool
     */
    private function listInterrupts(Marker $marker, int $owner, int $c): bool
    {
        $candidate = $this->stack[$owner + 1] ?? null;
        // C2-B-190, C2-B-228: before containers close, only a sibling fits in the last slot.
        if ($this->depth + 2 > Tables::BLOCK_DEPTH) {
            if ($this->depth >= Tables::BLOCK_DEPTH || $candidate === null || !$this->canAppendItem($candidate, $marker)) {
                return false;
            }
        }
        $kind = $this->stack[$owner]->kind;
        $inItem = $kind === Frame::ITEM || $kind === Frame::DESC || $kind === Frame::FOOTNOTE;
        if ($candidate !== null) {
            if ($candidate->kind === Frame::LIST) {
                return true;
            }
            // C2-B-228: only a marker body, not a quote, loses its nested list at its column.
            $body = $candidate->kind === Frame::DLIST ? $this->stack[$owner + 2] ?? null : $candidate;
            if ($body !== null && ($body->kind === Frame::ITEM || $body->kind === Frame::DESC || $body->kind === Frame::FOOTNOTE)) {
                if ($this->hasListBeforeQuote($owner + 2)) {
                    return true;
                }
            }

            // C2-B-022 holds at the description list's column; left of it C2-B-015 nests in the body. A term is a label
            // (C2-B-234): a marker past the column ends it as it ends a heading (carve#6758).
            if ($candidate->kind === Frame::DLIST) {
                $col = $c - $this->base;
                $nests = $this->leaf?->kind === Frame::TERM
                    ? $col !== $candidate->markerCol
                    : $col < $candidate->markerCol && $body !== null && $body->kind === Frame::DESC;
                if ($nests) {
                    return $inItem && $this->mayNest($marker);
                }
            }

            // C2-B-021: a marker without the quote mark closes a quote inside an item, when it may open a nested list (C2-B-056).
            return $candidate->kind === Frame::QUOTE && $inItem && $this->mayNest($marker);
        }

        return $inItem && $this->mayNest($marker);
    }

    private function hasListBeforeQuote(int $start): bool
    {
        for ($k = $start, $n = count($this->stack); $k < $n; $k++) {
            if ($this->stack[$k]->kind === Frame::QUOTE) {
                return false;
            }
            if ($this->stack[$k]->kind === Frame::LIST) {
                return true;
            }
        }

        return false;
    }

    /**
     * C2-B-056: a bullet or the value 1 opens a nested list without a blank line.
     *
     * @param \MarkupCarve\Carve\Block\Marker $marker
     *
     * @return bool
     */
    private function mayNest(Marker $marker): bool
    {
        return !$marker->ordered || $marker->value === 1 || $marker->value === -1;
    }

    /**
     * C2-B-016, C2-B-022, C2-B-023: a mark at an open description list's column.
     *
     * @param int $owner
     * @param int $j
     * @param int $c
     *
     * @return bool
     */
    private function descInterrupts(int $owner, int $j, int $c): bool
    {
        if ($this->descMark($j) === null) {
            return false;
        }
        $candidate = $this->stack[$owner + 1] ?? null;

        return $candidate !== null && $candidate->kind === Frame::DLIST && $c - $this->base === $candidate->markerCol;
    }

    /**
     * C2-B-067, C2-B-194: a term mark `::` or a description mark `:`, a space and content.
     * Returns [isTerm, contentOffset] or null.
     *
     * @param int $j
     *
     * @return array{0: bool, 1: int}|null
     */
    private function descMark(int $j): ?array
    {
        $s = $this->source;
        $le = $this->le;
        $term = $j + 1 < $le && $s[$j + 1] === ':';
        $k = $term ? $j + 2 : $j + 1;
        if ($k >= $le || $s[$k] !== ' ') {
            return null;
        }
        $k += strspn($s, ' ', $k, $le - $k);
        if ($k >= $le || $this->trimEnd($k) === $k) {
            return null;
        }

        return [$term, $k];
    }

    /**
     * C2-B-017, C2-B-018: a caption line interrupts one block image or math line, and closes a quote.
     *
     * @param \MarkupCarve\Carve\Block\Frame $leaf
     * @param int $owner
     * @param int $j
     *
     * @return bool
     */
    private function captionInterrupts(Frame $leaf, int $owner, int $j): bool
    {
        if ($leaf->kind !== Frame::PARAGRAPH || LineShapes::caption($this->source, $j, $this->le) < 0) {
            return false;
        }
        if ($owner === count($this->stack) - 1 && $leaf->n === 1 && $this->role($leaf) !== null) {
            return true;
        }
        $candidate = $this->stack[$owner + 1] ?? null;

        return $candidate !== null && $candidate->kind === Frame::QUOTE;
    }

    /**
     * C2-B-157, C2-B-158, C2-B-197, C2-B-198: the role of a paragraph of exactly one such line.
     *
     * @param \MarkupCarve\Carve\Block\Frame $p
     *
     * @return string|null
     */
    private function role(Frame $p): ?string
    {
        if ($p->n !== 1) {
            return null;
        }
        $a = $p->spans[0];
        $b = $p->spans[1];
        $ch = $this->source[$a] ?? '';
        if ($ch !== '!' && $ch !== '$') {
            return null;
        }
        if (LineShapes::isBlockImage($this->source, $a, $b)) {
            return 'image';
        }

        return LineShapes::isDisplayMath($this->source, $a, $b) ? 'math' : null;
    }

    /**
     * Opens the blocks of a line that no open leaf takes, in the context of its owner.
     *
     * @param int $owner
     * @param int $j
     * @param int $c
     *
     * @return void
     */
    private function openLine(int $owner, int $j, int $c): void
    {
        if ($this->pending !== null && $this->pending->depth > $owner) {
            $this->flushPending();
        }
        $ch = $this->source[$j];
        if ($ch === '-' || $ch === '*' || $ch === '.' || ctype_alnum($ch)) {
            $marker = $this->marker($j);
            if ($marker !== null) {
                $this->openMarker($owner, $marker, $j, $c);

                return;
            }
        }
        if ($ch === ':' && $this->openDescription($owner, $j, $c)) {
            return;
        }
        $this->closeTo($owner);
        $this->openBlock($j, $c);
    }

    /**
     * C2-B-049 to C2-B-055: a sibling item, or a new list.
     *
     * @param int $owner
     * @param \MarkupCarve\Carve\Block\Marker $m
     * @param int $j
     * @param int $c
     *
     * @return void
     */
    private function openMarker(int $owner, Marker $m, int $j, int $c): void
    {
        $candidate = $this->stack[$owner + 1] ?? null;
        if ($candidate !== null && $this->canAppendItem($candidate, $m)) {
            $this->closeTo($owner + 1);
            if ($this->depth + 1 > Tables::BLOCK_DEPTH) {
                $this->closeTo($owner);
                $this->openParagraph($j);

                return;
            }
            if ($this->blank > 0) {
                $candidate->loose = true;
            }
            $this->openItem($candidate, $m, $j, $c);

            return;
        }
        $this->closeTo($owner);
        // C2-B-190: a marker that opens a list and its item is tested as one.
        if ($this->depth + 2 > Tables::BLOCK_DEPTH) {
            $this->openParagraph($j);

            return;
        }
        $list = new Frame(Frame::LIST, $j);
        $list->key = $m->key;
        $list->markerCol = $c - $this->base;
        $list->marker = $m;
        $list->end = $m->end;
        $this->take($list);
        $this->push($list);
        $this->openItem($list, $m, $j, $c);
    }

    /**
     * @param \MarkupCarve\Carve\Block\Frame $list
     * @param \MarkupCarve\Carve\Block\Marker $m
     * @param int $j
     * @param int $c
     *
     * @return void
     */
    private function openItem(Frame $list, Marker $m, int $j, int $c): void
    {
        $item = new Frame(Frame::ITEM, $j);
        $item->markerCol = $c - $this->base;
        $boxCol = Utf8::columnBehind($this->source, $j, $m->box, $c);
        $item->task = $m->task;
        $item->attrs = $m->attrs;
        $item->end = $m->end;
        $list->items++;
        $this->push($item);
        // The task box and its required space occupy four columns (C2-B-046).
        // Further padding advances from the absolute column, including tab stops.
        $taskWidth = $m->task === null ? 0 : 4;
        $content = $m->box + $taskWidth;
        $col = $boxCol + $taskWidth;
        if ($content < $m->content) {
            $this->skipWs($content, $col);
        }
        // C2-B-027: a task box is content, so the content column of its item stands before it.
        $item->contentCol = ($m->task === null ? $col : $boxCol) - $this->base;
        $this->i = $content;
        $this->col = $col;
        if ($content < $this->le && $this->source[$content] === '+' && $this->markerPlus($content, $m)) {
            return;
        }
        $this->openLine(count($this->stack) - 1, $content, $this->col);
    }

    /**
     * C2-B-067 to C2-B-080: a term or a description.
     *
     * @param int $owner
     * @param int $j
     * @param int $c
     *
     * @return bool
     */
    private function openDescription(int $owner, int $j, int $c): bool
    {
        $mark = $this->descMark($j);
        if ($mark === null) {
            return false;
        }
        [$term, $content] = $mark;
        $candidate = $this->stack[$owner + 1] ?? null;
        if (
            $candidate !== null && $candidate->kind === Frame::DLIST && $c - $this->base === $candidate->markerCol
            && $this->blank < Tables::LIST_END_BLANK_LINES
        ) {
            $this->closeTo($owner + 1);
            if ($term) {
                $this->openTerm($j, $c, $content);

                return true;
            }

            return $this->openDesc($j, $c, $content);
        }
        // C2-B-074: a description line with no term above it is text.
        if (!$term) {
            return false;
        }
        $this->closeTo($owner);
        if ($this->depth + 1 > Tables::BLOCK_DEPTH) {
            return false;
        }
        $list = new Frame(Frame::DLIST, $j);
        $list->markerCol = $c - $this->base;
        $list->end = $j + 2;
        $this->take($list);
        $this->push($list);
        $this->openTerm($j, $c, $content);

        return true;
    }

    /**
     * C2-B-069, C2-B-075: a term is one inline leaf and takes no block opener.
     *
     * @param int $j
     * @param int $c
     * @param int $content
     *
     * @return void
     */
    private function openTerm(int $j, int $c, int $content): void
    {
        $f = new Frame(Frame::TERM, $j);
        $f->markerCol = $c - $this->base;
        $f->end = $this->le;
        // C2-B-069: spaces and tabs behind the mark's one space stand before the content column.
        $content += strspn($this->source, " \t", $content, max(0, $this->le - $content));
        $f->spans = [$content, $f->end];
        $f->n = 1;
        $this->take($f);
        $this->startLeaf($f);
    }

    /**
     * @param int $j
     * @param int $c
     * @param int $content
     *
     * @return bool
     */
    private function openDesc(int $j, int $c, int $content): bool
    {
        if ($this->depth + 1 > Tables::BLOCK_DEPTH) {
            return false;
        }
        $f = new Frame(Frame::DESC, $j);
        $f->markerCol = $c - $this->base;
        $f->end = $j + 1;
        $this->take($f);
        $this->push($f);
        $this->i = $content;
        $this->col = Utf8::columnBehind($this->source, $j, $content, $c);
        // C2-I-002: a tab before the first content of the description is indent, as behind a list marker.
        $k = $content;
        $kc = $this->col;
        $this->skipWs($k, $kc);
        $f->contentCol = $kc - $this->base;
        $this->openLine(count($this->stack) - 1, $k, $kc);

        return true;
    }

    /**
     * Opens a block other than a list item or a description entry in the innermost container.
     *
     * @param int $j
     * @param int $c
     *
     * @return void
     */
}
