<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Inline;

use MarkupCarve\Carve\Ast\Node\Code;
use MarkupCarve\Carve\Ast\Node\Emphasis;
use MarkupCarve\Carve\Ast\Node\Strong;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Generated\Tables;
use function count;
use function is_int;

/**
 * Internal scanner stage.
 *
 * @internal
 */
trait ScannerAtoms
{
    /**
     * @param int $i
     *
     * @return int The offset to go on at, or -1 when the character is text.
     */
    private function special(int $i): int
    {
        $t = $this->t;

        return match ($t[$i]) {
            '\\' => $this->backslash($i),
            '`' => $this->codeSpan($i, $i, 'code'),
            '<' => $this->angle($i),
            '{' => $this->brace($i),
            '}' => $this->closingBrace($i),
            '[' => $this->openBracket($i),
            ']' => $this->closeBracket($i),
            '^' => $this->caret($i),
            '*', '/' => $this->bare($i),
            "\n" => $this->lineBreak($i, $i, $this->hardBreaks ? NodeType::HardBreak : NodeType::SoftBreak),
            default => $this->sigilChar($i),
        };
    }

    /**
     * The characters of SPECIALS that start a sigil-like form.
     *
     * @param int $i
     *
     * @return int
     */
    private function sigilChar(int $i): int
    {
        return match ($this->t[$i]) {
            '!' => $this->bang($i),
            '$' => $this->dollar($i),
            '%' => $this->lineComment($i),
            ':' => $this->colon($i),
            '@', '#' => $this->sigil($i),
            default => -1,
        };
    }

    /**
     * Turns the pending text before `$ts` into a token.
     *
     * @param int $ts
     *
     * @return void
     */
    private function flush(int $ts): void
    {
        // The text in front of a part is not built again at the end of each: a last read of the whole content builds it.
        $start = $this->textStart < $this->from ? $this->from : $this->textStart;
        if ($ts > $start) {
            $this->tok[] = [self::TEXT, substr($this->t, $start, $ts - $start), $start, $ts, false];
        }
    }

    /**
     * @param array<mixed> $token
     *
     * @return int
     */
    private function emit(array $token): int
    {
        assert(is_int($token[2]) && is_int($token[3]));
        $this->flush($token[2]);
        $this->tok[] = $token;
        $this->textStart = $token[3];

        return $token[3];
    }

    /**
     * @param \MarkupCarve\Carve\Ast\NodeType $type
     * @param int $ts
     * @param int $te
     *
     * @return \MarkupCarve\Carve\Inline\InlineBuilder
     */
    public function node(NodeType $type, int $ts, int $te): InlineBuilder
    {
        $node = clone ($this->ctx->blanks[$type->value] ??= new InlineBuilder($type, $type->value));
        $base = $this->c->base;
        if ($base >= 0) {
            $node->start = $base + $ts;
            $node->end = $base + $te;
        } else {
            $node->start = $this->c->src($ts);
            $node->end = $this->c->src($te);
        }

        return $node;
    }

    /**
     * @param string $needle
     * @param int $from
     *
     * @return int
     */
    public function nextPos(string $needle, int $from): int
    {
        $memo = $this->memo ??= new ScanMemo();
        $c = $memo->next[$needle] ?? null;
        if ($c !== null && $from >= $c[0] && ($c[1] < 0 || $from <= $c[1])) {
            return $c[1];
        }
        $p = $from > $this->n ? false : strpos($this->t, $needle, $from);
        $r = $p === false ? -1 : $p;
        $memo->next[$needle] = [$from, $r];

        return $r;
    }

    /**
     * @param int $i
     *
     * @return int
     */
    private function lineEnd(int $i): int
    {
        $p = $this->nextPos("\n", $i);

        return $p < 0 ? $this->n : $p;
    }

    /**
     * Code point before `$i` with braced comments skipped (C2-I-026).
     *
     * @param int $i
     *
     * @return int
     */
    public function prevCp(int $i): int
    {
        return Chars::before($this->t, $this->commentStart[$i] ?? $i);
    }

    /**
     * Code point at `$i` with braced comments skipped; an escaped space reads as U+00A0 (C2-I-011).
     *
     * @param int $i
     *
     * @return int
     */
    public function nextCp(int $i): int
    {
        $t = $this->t;
        while ($i + 1 < $this->n && $t[$i] === '{' && $t[$i + 1] === '%') {
            $end = $this->braceCommentEnd($i);
            if ($end < 0) {
                break;
            }
            $i = $end;
        }
        if ($i + 1 < $this->n && $t[$i] === '\\' && $t[$i + 1] === ' ') {
            return 0xA0;
        }

        return Chars::at($t, $i);
    }

    /**
     * C2-I-026: offset behind consecutive formed braced comments.
     *
     * @param int $i
     *
     * @return int
     */
    public function afterComments(int $i): int
    {
        while ($i + 1 < $this->n && $this->t[$i] === '{' && $this->t[$i + 1] === '%') {
            $end = $this->braceCommentEnd($i);
            if ($end < 0) {
                break;
            }
            $i = $end;
        }

        return $i;
    }

    /**
     * The offset behind the braced comment that forms at `$i`, or -1. No atom spans a comment-only line (C2-B-138).
     *
     * @param int $i
     *
     * @return int
     */
    private function braceCommentEnd(int $i): int
    {
        if (Chars::isGlue(Chars::at($this->t, $i + 2))) {
            return -1;
        }
        $p = $this->nextPos('%}', $i + 2);

        return $p < 0 || $this->c->crossesAtomStop($i, $p + 2) ? -1 : $p + 2;
    }

    /**
     * C2-I-010 to C2-I-012, C2-I-102.
     *
     * @param int $i
     *
     * @return int
     */
    private function backslash(int $i): int
    {
        $t = $this->t;
        if ($i + 1 >= $this->n) {
            return $this->emit([self::NODE, $this->node(NodeType::HardBreak, $i, $i + 1), $i, $i + 1, false, null]);
        }
        $c = $t[$i + 1];
        if ($c === "\n") {
            return $this->lineBreak($i, $i + 1, NodeType::HardBreak);
        }
        if ($c === ' ') {
            if ($i + 2 >= $this->n) {
                return $this->emit([self::NODE, $this->node(NodeType::HardBreak, $i, $i + 2), $i, $i + 2, false, null]);
            }
            if ($t[$i + 2] === "\n") {
                return $this->lineBreak($i, $i + 2, NodeType::HardBreak);
            }

            return $this->emit([self::NODE, $this->node(NodeType::NonBreakingSpace, $i, $i + 2), $i, $i + 2, false, null]);
        }
        if (ctype_punct($c)) {
            // A run of escapes is one text token: the escapes behind the first are read the same way one at a time,
            // and the finisher joins their pieces into one text.
            $end = $i + 2;
            $value = $c;
            while ($end + 1 < $this->n && $t[$end] === '\\' && ctype_punct($t[$end + 1])) {
                $value .= $t[$end + 1];
                $end += 2;
            }

            return $this->emit([self::TEXT, $value, $i, $end, true]);
        }

        return -1;
    }

    /**
     * C2-I-102, C2-I-103: a break owns its line ending and the indent after it.
     *
     * @param int $start
     * @param int $nl
     * @param \MarkupCarve\Carve\Ast\NodeType $type
     *
     * @return int
     */
    private function lineBreak(int $start, int $nl, NodeType $type): int
    {
        if ($start === $nl) {
            $this->altImages?->endLine($nl, count($this->frames), count($this->capDelims) + $this->depthTextNotes);
        }
        $end = $nl + 1 + strspn($this->t, " \t", $nl + 1);
        $node = isset($this->breakStart[$start])
            ? $this->ctx->node($type, $this->breakStart[$start], $this->c->src($end)) : $this->node($type, $start, $end);

        if ($this->noteImages !== null) {
            $this->startLine($this->noteImages, $nl + 1, $end);
        } elseif ($this->altImages?->inParts && $this->notesOpen === 0 && $this->capDelims === []) {
            $this->altImages->startLine($end, count($this->frames), $this->openEntries());
        }

        return $this->emit([self::NODE, $node, $start, $end, false, null]);
    }

    /**
     * @param int $i
     *
     * @return int
     */
    private function bang(int $i): int
    {
        $c = $this->t[$i + 1] ?? '';
        if ($c === '`') {
            return $this->codeSpan($i, $i + 1, 'literal');
        }
        if ($c === '[') {
            return $this->pushFrameOrText(self::F_IMAGE, $i, $i + 2, '');
        }

        return -1;
    }

    /**
     * C2-I-019: `$` and `$$` glued before a backtick run.
     *
     * @param int $i
     *
     * @return int
     */
    private function dollar(int $i): int
    {
        $t = $this->t;
        if ($i + 2 < $this->n && $t[$i + 1] === '$' && $t[$i + 2] === '`') {
            return $this->codeSpan($i, $i + 2, 'display');
        }
        if ($i + 1 < $this->n && $t[$i + 1] === '`') {
            return $this->codeSpan($i, $i + 1, 'inline');
        }

        return -1;
    }

    /**
     * The index of the first run at or after an offset: a scan of a later part starts behind the runs in front.
     *
     * @param array<int> $list
     * @param int $from
     */
    private function firstRun(array $list, int $from): int
    {
        $low = 0;
        $high = count($list);
        while ($low < $high) {
            $middle = ($low + $high) >> 1;
            if ($list[$middle] < $from) {
                $low = $middle + 1;
            } else {
                $high = $middle;
            }
        }

        return $low;
    }

    /**
     * The next backtick run of exactly `$len` at or after `$from`, or -1.
     *
     * @param int $len
     * @param int $from
     *
     * @return int
     */
    private function closingRun(int $len, int $from): int
    {
        // The next run closes when it has the length; only then is the index of all runs not needed.
        $q = strpos($this->t, '`', $from);
        if ($q === false) {
            return -1;
        }
        if (strspn($this->t, '`', $q) === $len) {
            return $q;
        }
        $memo = $this->memo ??= new ScanMemo();
        if ($memo->runs === null) {
            $memo->runs = [];
            $t = $this->t;
            $p = 0;
            while (($p = strpos($t, '`', $p)) !== false) {
                $l = strspn($t, '`', $p);
                $memo->runs[$l][] = $p;
                $p += $l;
            }
        }
        $list = $memo->runs[$len] ?? [];
        $count = count($list);
        $k = $this->runPtr[$len] ?? $this->firstRun($list, $from);
        while ($k < $count && $list[$k] < $from) {
            $k++;
        }
        $this->runPtr[$len] = $k;

        return $k < $count ? $list[$k] : -1;
    }

    /**
     * C2-I-014 to C2-I-022.
     *
     * @param int $start
     * @param int $run
     * @param string $kind
     *
     * @return int
     */
    private function codeSpan(int $start, int $run, string $kind): int
    {
        $t = $this->t;
        $len = strspn($t, '`', $run);
        $close = $this->closingRun($len, $run + $len);
        if ($close < 0 || $this->c->crossesAtomStop($start, $close)) {
            // C2-I-017: the whole opener is text, and the scan resumes behind its run.
            return $run + $len;
        }
        $value = substr($t, $run + $len, $close - $run - $len);
        $end = $close + $len;
        // C2-I-016
        if (str_starts_with($value, ' `')) {
            $value = substr($value, 1);
        }
        if (str_ends_with($value, '` ')) {
            $value = substr($value, 0, -1);
        }
        if ($kind === 'code') {
            $raw = $this->rawSuffix($end);
            if ($raw !== null) {
                $node = $this->node(NodeType::RawInline, $start, $raw[1]);
                $node->variant = $raw[0];
                $node->value = $value;

                return $this->emit([self::NODE, $node, $start, $raw[1], false, null]);
            }
        }
        if ($kind === 'code') {
            $closed = $this->closedCode($value, $start, $end);
            if ($closed !== null) {
                return $this->emit([self::NODE, $closed, $start, $end, true, null]);
            }
            $node = $this->node(NodeType::Code, $start, $end);
        } elseif ($kind === 'literal') {
            $node = $this->node(NodeType::LiteralInline, $start, $end);
        } else {
            $node = $this->node(NodeType::Math, $start, $end);
            $node->display = $kind === 'display';
        }
        $node->value = $value;

        return $this->emit([self::NODE, $node, $start, $end, true, null]);
    }

    /**
     * A code span the finisher would close as it is, closed now: in a typed parse that closes nodes as it pairs them,
     * with no attribute block glued to it and no abbreviation to look for around it.
     */
    private function closedCode(string $value, int $start, int $end): ?Code
    {
        if ($this->closer === null || $this->ctx->abbreviations !== [] || ($this->t[$end] ?? '') === '{') {
            return null;
        }
        $base = $this->c->base;

        return $base >= 0
            ? $this->closer->code($value, $base + $start, $base + $end)
            : $this->closer->code($value, $this->c->src($start), $this->c->src($end));
    }

    /**
     * A plain pair the finisher would close as it is (`closedCode()`), when its text has nothing to replace.
     */
    private function closedPair(string $m, int $i, int $j): Strong|Emphasis|null
    {
        if ($this->closer === null || $this->ctx->abbreviations !== [] || ($this->t[$j + 1] ?? '') === '{') {
            return null;
        }
        $length = $j - $i - 1;
        if ($length === 0 || strcspn($this->t, Tables::SMART_TRIGGERS, $i + 1, $length) !== $length) {
            return null;
        }
        $value = substr($this->t, $i + 1, $length);
        $base = $this->c->base;
        if ($base >= 0) {
            return $this->closer->wrapped($m === '*', $value, $base + $i, $base + $j + 1, $base + $i + 1, $base + $j);
        }
        $c = $this->c;

        return $this->closer->wrapped($m === '*', $value, $c->src($i), $c->src($j + 1), $c->src($i + 1), $c->src($j));
    }

    /**
     * C2-I-021: `{=name}` glued to a closed plain code span.
     *
     * @param int $i
     *
     * @return array{0: string, 1: int}|null
     */
    private function rawSuffix(int $i): ?array
    {
        $t = $this->t;
        if ($i + 2 >= $this->n || $t[$i] !== '{' || $t[$i + 1] !== '=' || strspn($t[$i + 2], Tables::RAW_NAME_FIRST) === 0) {
            return null;
        }
        $k = 1 + strspn($t, Tables::RAW_NAME_REST, $i + 3);
        if ($i + 2 + $k >= $this->n || $t[$i + 2 + $k] !== '}') {
            return null;
        }

        return [substr($t, $i + 2, $k), $i + 3 + $k];
    }
}
