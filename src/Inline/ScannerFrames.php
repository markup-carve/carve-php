<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Inline;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Generated\Tables;
use function count;

/**
 * Internal scanner stage.
 *
 * @internal
 */
trait ScannerFrames
{
    /**
     * @param int $kind
     * @param int $ts
     * @param int $cs
     * @param string $name
     *
     * @return int
     */
    private function pushFrame(int $kind, int $ts, int $cs, string $name): int
    {
        $probes = $this->passOwn !== null && $this->readsOwnInPass($kind, $ts);
        // C2-I-118: an opener at the cap is text.
        if ($this->atDepthCap()) {
            $this->capHit = true;
            $this->refusedFrom = min($this->refusedFrom, $ts);

            return -1;
        }
        if ($kind === self::F_FOOTNOTE) {
            $this->notesOpen++;
            $this->noteStates[$ts] = -1;
            if ($this->candidateNotes !== null && isset($this->candidateNotes[$ts]) && $this->candidateNotesOpen++ === 0) {
                $this->passOwn?->start($this->depth + count($this->frames) + count($this->capDelims) + $this->depthTextNotes);
            }
        } elseif ($kind === self::F_IMAGE) {
            $this->altImages?->openImage();
        }
        if ($probes) {
            $this->probesOpen++;
            $this->probeFrames[$ts] = true;
        }
        $this->flush($ts);
        $this->frames[] = [$kind, count($this->tok), $ts, $cs, $name, $this->capDelims, $this->capPoison];
        $this->tok[] = [self::TEXT, substr($this->t, $ts, $cs - $ts), $ts, $cs, false];
        $this->textStart = $cs;

        return $cs;
    }

    /**
     * C2-I-089: `^`, which with `[` behind it may open a note.
     *
     * @param int $i
     *
     * @return int
     */
    private function caret(int $i): int
    {
        if (isset($this->textNotes[$i]) && !$this->caretsOrdinary($i)) {
            if ($this->textNotes[$i] === $i + 1) {
                // C2-I-118: an unclosed note read as text still bounds what was read inside it while it was pushed.
                $this->depthTextNotes++;
                $this->textNoteFloors[] = [count($this->frames), count($this->capDelims)];
            }

            return $i + 2;
        }
        if ($i + 1 >= $this->n || $this->t[$i + 1] !== '[') {
            return -1;
        }
        if (!$this->caretPairOrdinary($i)) {
            return $this->noteOpener($i);
        }
        if ($this->candidateNotesOpen > 0 && isset($this->candidateNotes[$i])) {
            $this->swallowed[] = $i;
        }

        return -1;
    }

    private function collectSwallowedOpen(): void
    {
        if ($this->swallowed === []) {
            return;
        }
        // Past the cap (C2-I-118) a closer may pop a swallowed `[` that its own reading keeps open.
        $open = $this->passOwn?->on ? $this->passOwn->unclosed() : [];
        foreach ($this->frames as $frame) {
            $open[$frame[2]] = true;
        }
        foreach ($this->swallowed as $start) {
            if (isset($open[$start + 1])) {
                $this->swallowedOpen[] = $start;
            }
        }
    }

    /**
     * Candidate passes: counts an opener in the own readings of the swallowed notes, and returns whether it is the `[`
     * of a candidate note an open candidate note swallowed.
     */
    private function readsOwnInPass(int $kind, int $ts): bool
    {
        $probes = $kind === self::F_BRACKET && $this->candidateNotesOpen > 0 && $ts > 0 && $this->t[$ts - 1] === '^'
            && isset($this->candidateNotes[$ts - 1]);
        $own = $this->passOwn;
        if ($own === null || !$own->on) {
            return $probes;
        }
        $own->open();
        $open = $this->depth + count($this->frames) + count($this->capDelims) + $this->depthTextNotes;
        if ($probes && $own->reads($open, $this->probesOpen)) {
            $own->add($ts);
        }

        return $probes;
    }

    /**
     * C2-I-118: whether an opener read now is text.
     */
    private function atDepthCap(): bool
    {
        $open = $this->depth + count($this->frames) + count($this->capDelims) + $this->depthTextNotes;
        if ($open > $this->depthPeak) {
            $this->depthPeak = $open;
        }

        return $open >= Tables::INLINE_DEPTH;
    }

    private function closeNote(int $start, int $close): void
    {
        $this->notesOpen--;
        $this->noteStates[$start] = $close;
        $this->altImages?->closeNote();
        if ($this->notesOpen === 0 && $this->candidateNotes === null && !$this->caretsOpen) {
            $this->altImages?->leaveNotes();
        }
        if ($this->candidateNotes !== null && isset($this->candidateNotes[$start]) && --$this->candidateNotesOpen === 0) {
            $this->passOwn?->stop();
        }
    }

    private function leaveProbe(int $start): void
    {
        if ($this->passOwn === null) {
            return;
        }
        if ($this->passOwn->on) {
            $this->passOwn->close();
        }
        if (isset($this->probeFrames[$start])) {
            unset($this->probeFrames[$start]);
            $this->probesOpen--;
        }
    }

    /**
     * C2-I-118: a failed opener is text as a whole; scanning resumes behind it.
     *
     * @param int $kind
     * @param int $ts
     * @param int $cs
     * @param string $name
     *
     * @return int
     */
    private function pushFrameOrText(int $kind, int $ts, int $cs, string $name): int
    {
        $next = $this->pushFrame($kind, $ts, $cs, $name);

        return $next < 0 ? $cs : $next;
    }

    /**
     * C2-I-087: `[^label]` is a footnote reference; with no label the bracket is text.
     *
     * @param int $i
     *
     * @return int
     */
    private function openBracket(int $i): int
    {
        if ($i + 1 < $this->n && $this->t[$i + 1] === '^' ? $this->caretPairOrdinary($i) : $this->caretsOrdinary($i)) {
            return $this->pushFrame(self::F_BRACKET, $i, $i + 1, '');
        }
        if ($i + 1 < $this->n && $this->t[$i + 1] === '^') {
            $close = $this->label($i + 2);
            if ($close < 0) {
                return -1;
            }
            $key = Chars::fold(substr($this->t, $i + 2, $close - $i - 2));
            if ($key === '') {
                return -1;
            }
            $node = $this->node(NodeType::FootnoteRef, $i, $close + 1);
            $node->key = $key;
            $node->namespace = 'footnote';

            return $this->emit([self::NODE, $node, $i, $close + 1, true, null]);
        }

        return $this->pushFrame(self::F_BRACKET, $i, $i + 1, '');
    }

    /**
     * C2-I-089: an `^[` outside every note. Without its note reading's close it is text, and only those two
     * characters; when it would close only because a caret pair inside it opens, the caret pairs up to that close
     * are ordinary brackets.
     *
     * @param int $i
     *
     * @return int
     */
    private function noteOpener(int $i): int
    {
        if ($this->candidateNotes !== null) {
            return $this->pushFrameOrText(self::F_FOOTNOTE, $i, $i + 2, '');
        }
        if ($this->notePlan === null || isset($this->notePlan[0][$i + 1]) || ($this->closingNotes[$i] ?? -1) >= 0) {
            return $this->pushFrameOrText(self::F_FOOTNOTE, $i, $i + 2, '');
        }
        $close = $this->notePlan[1][$i + 1] ?? -1;
        // A preceding unclosed note can swallow this pair in the first scan. If it closes on its own without
        // another caret bracket inside it, that missing first-scan entry does not demote this note.
        if ($close === $i + 2) {
            return $this->pushFrameOrText(self::F_FOOTNOTE, $i, $i + 2, '');
        }
        if ($close >= 0 && !$this->hasInnerPlannedCaret($i + 1, $close)) {
            return $this->pushFrameOrText(self::F_FOOTNOTE, $i, $i + 2, '');
        }
        // The earlier scan could not push a note already at the cap, so it leaves no depth-only entry.
        if (
            $close < 0
            && $this->depth + count($this->frames) + count($this->capDelims) + $this->depthTextNotes < Tables::INLINE_DEPTH
        ) {
            $this->depthTextNotes++;
            $this->textNoteFloors[] = [count($this->frames), count($this->capDelims)];
        }
        $this->ordinaryUntil = $close;

        return $i + 2;
    }

    /**
     * A text note inside the closing bracket ends with it.
     */
    private function dropTextNoteFloors(): void
    {
        $frames = count($this->frames);
        $floor = end($this->textNoteFloors);
        while ($floor !== false && $floor[0] > $frames) {
            array_pop($this->textNoteFloors);
            $floor = end($this->textNoteFloors);
        }
    }

    /**
     * C2-I-089: only a caret bracket that opened in the all-open scan can make this note close by changing the stack.
     */
    private function hasInnerPlannedCaret(int $opener, int $close): bool
    {
        if ($this->plannedCaretStarts === null) {
            $this->plannedCaretStarts = array_keys(($this->notePlan[1] ?? []) + $this->plannedRefCloses);
            sort($this->plannedCaretStarts, SORT_NUMERIC);
        }
        $starts = $this->plannedCaretStarts;
        $lo = 0;
        $hi = count($starts);
        while ($lo < $hi) {
            $mid = ($lo + $hi) >> 1;
            if ($starts[$mid] <= $opener) {
                $lo = $mid + 1;
            } else {
                $hi = $mid;
            }
        }

        return isset($starts[$lo]) && $starts[$lo] <= $close;
    }

    /**
     * C2-I-089: whether a caret pair at `$i` opens nothing.
     *
     * @param int $i
     *
     * @return bool
     */
    private function caretsOrdinary(int $i): bool
    {
        if ($this->candidateNotes !== null) {
            return $this->candidateNotesOpen > 0 || $this->insideTextNote($i);
        }

        return $i <= $this->ordinaryUntil || $this->insideTextNote($i)
            || (!$this->caretsOpen && $this->insideFootnote());
    }

    private function insideTextNote(int $i): bool
    {
        $lo = 0;
        $hi = count($this->textNoteStarts);
        while ($lo < $hi) {
            $mid = ($lo + $hi) >> 1;
            if ($this->textNoteStarts[$mid] < $i) {
                $lo = $mid + 1;
            } else {
                $hi = $mid;
            }
        }

        return $lo > 0 && $i < $this->textNoteReach[$lo - 1];
    }

    /**
     * caretsOrdinary() for a caret pair the scan reads, noting one read inside a note.
     */
    private function caretPairOrdinary(int $i): bool
    {
        if ($this->notesOpen > 0 && $this->candidateNotes === null) {
            $this->altImages?->caretInNote($i);
        }
        if (!$this->caretsOrdinary($i)) {
            return false;
        }
        $this->caretInNote = $this->caretInNote || $this->notesOpen > 0;

        return true;
    }

    private function insideFootnote(): bool
    {
        return $this->notesOpen > 0;
    }

    /**
     * C2-I-076, C2-I-077: the label runs to the next `]` that no backslash escapes; a line comment in it
     * leaves it unclosed, except in the alt text of an image (C2-I-074). Returns the offset of that `]` or -1.
     *
     * @param int $q
     *
     * @return int
     */
    private function label(int $q): int
    {
        [$stop, $close] = $this->labelEnd($q, !$this->lineBlock);
        if ($close < 0 && $stop < $this->n) {
            [, $close] = $this->altImages?->keepsInLabel($stop) ? $this->labelEnd($q, false) : [$stop, -1];
            if ($close >= 0) {
                $this->altImages?->keepInLabel($stop);
            }
        }

        return $close;
    }

    /**
     * Where the read of a label stopped, and the `]` there or -1.
     *
     * @return array{int, int}
     */
    private function labelEnd(int $q, bool $comments): array
    {
        $memo = $this->memo ??= new ScanMemo();
        [$from, $stop, $close] = $memo->labels[(int)$comments];
        if ($q > $from && $q <= $stop && $from >= 0) {
            return [$stop, $close];
        }
        $t = $this->t;
        $n = $this->n;
        $p = $q;
        $close = -1;
        while ($p < $n) {
            $p += strcspn($t, $comments ? ']\\%' : ']\\', $p);
            if ($p >= $n) {
                break;
            }
            $c = $t[$p];
            if ($c === ']') {
                $close = $p;

                break;
            }
            if ($c === '\\') {
                $p += ($p + 1 < $n && ctype_punct($t[$p + 1])) ? 2 : 1;

                continue;
            }
            if ($p + 1 < $n && $t[$p + 1] === '%' && Chars::isSpace(Chars::before($t, $p))) {
                break;
            }
            $p++;
        }
        $stop = min($p, $n);
        $memo->labels[(int)$comments] = [$q, $stop, $close];

        return [$stop, $close];
    }
}
