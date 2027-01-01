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
        $this->reading?->open($ts, count($this->frames));
        // C2-I-118: an opener at the cap is text.
        if ($this->atDepthCap()) {
            $this->capHit = true;
            $this->refusedFrom = min($this->refusedFrom, $ts);
            $this->refuseInNote($ts);
            if ($kind === self::F_EXTENSION) {
                $this->reading?->refuseExtension();
            }

            return -1;
        }
        if ($kind === self::F_FOOTNOTE) {
            $this->openNote($ts);
        } elseif ($kind === self::F_IMAGE) {
            $this->altImages?->openImage($ts);
        } elseif ($kind === self::F_EXTENSION) {
            $this->reading?->openExtension(count($this->frames));
        }
        $this->flush($ts);
        $this->frames[] = [$kind, count($this->tok), $ts, $cs, $name, $this->capDelims, $this->capPoison];
        $this->tok[] = [self::TEXT, substr($this->t, $ts, $cs - $ts), $ts, $cs, false];
        $this->textStart = $cs;

        return $cs;
    }

    /**
     * C2-I-118: whether an opener read now is text.
     */
    private function atDepthCap(): bool
    {
        $open = $this->openEntries();
        if ($open > $this->depthPeak) {
            $this->depthPeak = $open;
        }

        return $open >= Tables::INLINE_DEPTH;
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
                $this->reading?->keepPercent($stop);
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
