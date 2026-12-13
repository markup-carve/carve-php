<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Inline;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Generated\UnicodeTables;
use function count;
use function in_array;
use function ord;

/**
 * Internal scanner stage.
 *
 * @internal
 */
trait ScannerDelimiters
{
    /**
     * C2-I-090: a sigil starts a form at the content start or after a character that is no letter or number.
     *
     * @param int $i
     *
     * @return bool
     */
    private function boundary(int $i): bool
    {
        return !Chars::isWord($this->prevCp($i));
    }

    /**
     * C2-I-093, C2-I-094: a symbol or the opener of an inline extension.
     *
     * @param int $i
     *
     * @return int
     */
    private function colon(int $i): int
    {
        $t = $this->t;
        if ($i + 1 >= $this->n || !$this->boundary($i)) {
            return -1;
        }
        $c = $t[$i + 1];
        if (strspn($c, Tables::SIGIL_SYMBOL_FIRST) === 1) {
            $k = 1 + strspn($t, Tables::SIGIL_SYMBOL_REST, $i + 2);
            $close = $i + 1 + $k;
            if ($close < $this->n && $t[$close] === ':' && $t[$close - 1] !== '-') {
                $node = $this->node(NodeType::Symbol, $i, $close + 1);
                $node->name = substr($t, $i + 1, $k);

                return $this->emit([self::NODE, $node, $i, $close + 1, true, null]);
            }
        }
        if (
            ($this->prevCp($i) !== 0x3A || $this->escapedColonBefore($i))
            && strspn($c, Tables::SIGIL_INLINE_EXTENSION_FIRST) === 1
        ) {
            $k = 1 + strspn($t, Tables::SIGIL_INLINE_EXTENSION_REST, $i + 2);
            $b = $i + 1 + $k;
            if ($b < $this->n && $t[$b] === '[' && !in_array($t[$b - 1], ['-', '_'], true)) {
                return $this->pushFrameOrText(self::F_EXTENSION, $i, $b + 1, substr($t, $i + 1, $k));
            }
        }

        return -1;
    }

    /**
     * C2-I-129: an escaped colon frees the following colon, also across braced comments.
     */
    private function escapedColonBefore(int $i): bool
    {
        while (isset($this->commentStart[$i])) {
            $i = $this->commentStart[$i];
        }
        if (($this->t[$i - 1] ?? '') !== ':') {
            return false;
        }
        $slashes = 0;
        for ($at = $i - 2; $at >= 0 && $this->t[$at] === '\\'; $at--) {
            $slashes++;
        }

        return $slashes % 2 === 1;
    }

    /**
     * @param array{int, int, int, int, string, int} $token
     *
     * @return int
     */
    private function delim(array $token): int
    {
        $this->delims = true;
        if ($this->capTracking) {
            // The pairing pass sees other open entries; the decision uses those open when the scan read it.
            $capDepth = $this->depth + count($this->frames) + count($this->capDelims) + $this->depthTextNotes;
            if (!$this->trackCapDelimiter($token[1], $token[2], $token[3], $token[4], $token[5])) {
                $token[self::CAP_DEPTH] = $capDepth;
            }
            if ($this->capText) {
                $this->capText = false;

                return $token[3];
            }
        }
        if ($token[1] === self::OPENER) {
            $this->openBraces[] = [$token[4], $token[2]];
        } elseif ($token[1] === self::CLOSER) {
            for ($i = count($this->openBraces) - 1; $i >= 0; $i--) {
                if ($this->openBraces[$i][0] === $token[4]) {
                    // Pops, not a slice: a copy of the stack at each closer made deep nesting quadratic.
                    for ($drop = count($this->openBraces) - $i; $drop > 0; $drop--) {
                        array_pop($this->openBraces);
                    }

                    break;
                }
            }
        }

        return $this->emit($token);
    }

    /**
     * C2-I-118: delimiter openers count while a later bracket opener is read.
     *
     * @param int $role BARE, OPENER or CLOSER.
     * @param int $start
     * @param int $end
     * @param string $mark
     * @param int $flags
     */
    private function trackCapDelimiter(int $role, int $start, int $end, string $mark, int $flags): bool
    {
        if ($role === self::OPENER) {
            $this->openCapDelimiter('{' . $mark, $end);

            return false;
        }
        if ($role === self::CLOSER) {
            if ($this->closeCapDelimiter('{' . $mark, $start, false)) {
                return true;
            }
            if (($flags & self::FALLBACK) === 0) {
                return false;
            }
        }

        return $this->trackCapBare($role === self::BARE, $flags, $mark, $start, $end);
    }

    /**
     * C2-I-057: a closer with no braced opener falls back to its bare mark.
     *
     * @param bool $bare
     * @param int $flags
     * @param string $mark
     * @param int $start
     * @param int $end
     */
    private function trackCapBare(bool $bare, int $flags, string $mark, int $start, int $end): bool
    {
        if (($flags & self::CAN_CLOSE) !== 0 && $this->closeCapDelimiter($mark, $start, true)) {
            return true;
        }
        if (($flags & self::CAN_OPEN) !== 0) {
            // A braced closer read as a bare opener at the cap is text: it can close nothing either.
            $this->capText = !$this->openCapDelimiter($mark, $end) && !$bare && ($flags & self::CAN_CLOSE) === 0;

            return false;
        }
        if ($bare && ($flags & self::POISON) !== 0) {
            $this->capPoison[$mark]++;
        }

        return false;
    }

    /**
     * Returns whether the opener counts; one at the cap does not.
     */
    private function openCapDelimiter(string $kind, int $end): bool
    {
        if ($this->depth + count($this->frames) + count($this->capDelims) + $this->depthTextNotes >= Tables::INLINE_DEPTH) {
            return false;
        }
        $this->capDelims[] = [$kind, $this->capPoison['*'], $this->capPoison['/'], $end];
        $this->passOwn?->drop();

        return true;
    }

    private function closeCapDelimiter(string $kind, int $start, bool $bare): bool
    {
        // C2-I-007: a delimiter inside a bracket construct cannot close one outside it.
        $base = $this->frames === [] ? 0 : count($this->frames[count($this->frames) - 1][5]);
        $floor = end($this->textNoteFloors);
        if ($floor !== false) {
            $base = max($base, $floor[1]);
        }
        for ($i = count($this->capDelims) - 1; $i >= $base; $i--) {
            $entry = $this->capDelims[$i];
            if ($entry[0] === $kind) {
                if ($bare && $this->capPoison[$kind] > $entry[$kind === '*' ? 1 : 2] || (!$bare && $entry[3] === $start)) {
                    if ($i === count($this->capDelims) - 1) {
                        array_pop($this->capDelims);
                    } else {
                        array_splice($this->capDelims, $i, 1);
                    }
                } else {
                    // Pops, not a slice, as in `delim()`: a copy at each closer made deep nesting quadratic.
                    for ($drop = count($this->capDelims) - $i; $drop > 0; $drop--) {
                        array_pop($this->capDelims);
                    }
                    if (!$bare) {
                        $this->capPoison['*'] = $entry[1];
                        $this->capPoison['/'] = $entry[2];
                    }
                }

                return true;
            }
        }

        return false;
    }

    /**
     * @param int $i
     *
     * @return int
     */
    private function captionMark(int $i): int
    {
        $this->attaches = true;

        return $this->emit([self::NODE, $this->node(NodeType::CaptionNumber, $i, $i + 1), $i, $i + 1, false, null]);
    }

    /**
     * C2-I-092: a mention or a tag.
     *
     * @param int $i
     *
     * @return int
     */
    private function sigil(int $i): int
    {
        $t = $this->t;
        $chars = Tables::SIGIL_MENTION_CHARS;
        if (!$this->boundary($i)) {
            // C2-B-207: the caption mark has no boundary on its left.
            return $this->caption && $t[$i] === '#' && ($i + 1 >= $this->n || strspn($t[$i + 1], $chars) === 0)
                ? $this->captionMark($i) : -1;
        }
        // The run is read before a trailing dot or hyphen is trimmed: `#tag-é` and `#tag.é` are text.
        $run = $i + 1 + strspn($t, $chars . '.', $i + 1);
        if ($run > $i + 1 && $run < $this->n && ord($t[$run]) >= 0x80) {
            $cp = Chars::at($t, $run);
            if (Chars::isWord($cp) || Chars::inRanges($cp, UnicodeTables::UNICODE_MARK_RANGES)) {
                return $run;
            }
        }
        $j = $i + 1;
        while (true) {
            $k = strspn($t, $chars, $j);
            if ($k === 0) {
                break;
            }
            $j += $k;
            if ($j + 1 < $this->n && $t[$j] === '.' && strspn($t[$j + 1], $chars) === 1) {
                $j++;

                continue;
            }

            break;
        }
        while ($j > $i + 1 && ($t[$j - 1] === '-' || $t[$j - 1] === '.')) {
            $j--;
        }
        $name = substr($t, $i + 1, $j - $i - 1);
        if ($this->caption && $t[$i] === '#' && ($i + 1 >= $this->n || strspn($t[$i + 1], $chars) === 0)) {
            // C2-B-150, C2-B-207: the finisher keeps the first mark of the top-level list.
            return $this->captionMark($i);
        }
        if ($name === '' || strpbrk($name, 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz') === false) {
            return -1;
        }
        if ($t[$i] === '@') {
            $node = $this->node(NodeType::Mention, $i, $j);
            $node->name = $name;
            $node->variant = 'user';
        } else {
            $node = $this->node(NodeType::Tag, $i, $j);
            $node->name = $name;
        }

        return $this->emit([self::NODE, $node, $i, $j, false, null]);
    }
}
