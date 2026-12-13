<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Inline;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\AttributeParser;
use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Snippet\Syntax;
use function count;
use function ord;

/**
 * Internal scanner stage.
 *
 * @internal
 */
trait ScannerConstructs
{
    /**
     * C2-I-073, C2-I-096, C2-I-122 to C2-I-124.
     *
     * @param int $i
     *
     * @return int
     */
    private function angle(int $i): int
    {
        $t = $this->t;
        if ($i + 2 < $this->n && $t[$i + 1] === '/' && $t[$i + 2] === '#') {
            $from = $i + 3;
            if ($from > $this->xrefCache[0] && $from <= $this->xrefCache[1]) {
                $stop = $this->xrefCache[1];
            } else {
                $stop = $from + strcspn($t, "> \n", $from);
                $this->xrefCache = [$from, $stop];
            }
            if ($stop > $from && $stop < $this->n && $t[$stop] === '>') {
                $node = $this->node(NodeType::Xref, $i, $stop + 1);
                $node->key = substr($t, $from, $stop - $from);
                $node->namespace = 'heading';

                return $this->emit([self::NODE, $node, $i, $stop + 1, false, null]);
            }

            return -1;
        }
        $gt = $this->nextPos('>', $i + 1);
        if ($gt < 0) {
            return -1;
        }
        $body = substr($t, $i + 1, $gt - $i - 1);
        $email = false;
        $autolink = $this->autolink ??= new AutolinkRecognizer();
        if (!$autolink->isUrl($body)) {
            if (!$autolink->isEmail($body)) {
                return -1;
            }
            $email = true;
        }
        $node = $this->node(NodeType::Autolink, $i, $gt + 1);
        $node->href = $email ? 'mailto:' . $body : $body;
        if ($email) {
            $node->text = $body;
        }

        return $this->emit([self::NODE, $node, $i, $gt + 1, true, null]);
    }

    public static function isUrl(string $value): bool
    {
        return (new AutolinkRecognizer())->isUrl($value);
    }

    public static function isEmail(string $value): bool
    {
        return (new AutolinkRecognizer())->isEmail($value);
    }

    /**
     * C2-I-043: attribute block, braced comment, editorial comment, braced opener, text.
     *
     * @param int $i
     *
     * @return int
     */
    private function brace(int $i): int
    {
        $t = $this->t;
        // C2-I-128: a snippet use is read before the forms at an opening brace.
        if ($i + 1 < $this->n && $t[$i + 1] === '{') {
            $use = Syntax::useEnd($t, $i, $this->n);
            if ($use > 0) {
                $node = $this->node(NodeType::SnippetUse, $i, $use);
                $node->name = Syntax::useName($t, $i);
                $node->variant = 'inline';
                $this->ctx->snippetUse = true;

                return $this->emit([self::NODE, $node, $i, $use, false, null]);
            }
        }
        // An attribute block starts with a space, `}` or the first character of a part (C2-I-028).
        if (strspn($t, self::ATTR_STARTS, $i + 1, 1) === 1) {
            $attrs = new Attrs();
            $end = AttributeParser::read($t, $i, $this->lineEnd($i), $attrs);
            if ($end > 0) {
                $this->sourceIdRange($attrs);
                $this->attaches = true;

                // C2-I-040: an empty block joins only the glued run of a span or inline extension; the finisher checks.
                return $this->emit([self::ATTR, $attrs, $i, $end, strspn($t, ' ', $i + 1, $end - $i - 2) === $end - $i - 2]);
            }
        }
        if ($i + 1 >= $this->n) {
            return -1;
        }
        $m = $t[$i + 1];
        if ($m === '%') {
            $close = $this->braceCommentEnd($i);
            if ($close > 0 && !$this->c->crossesAtomStop($i, $close)) {
                $node = $this->node(NodeType::Comment, $i, $close);
                $node->variant = 'braced';
                $node->value = self::trimOne(substr($t, $i + 2, $close - $i - 4));
                $this->commentStart[$close] = $i;

                return $this->emit([self::NODE, $node, $i, $close, false, null]);
            }

            return -1;
        }
        if ($m === '#') {
            // C2-I-063: the first `#}` decides; the comment is a host (C2-I-036).
            $p = Chars::isGlue(Chars::at($t, $i + 2)) ? -1 : $this->nextPos('#}', $i + 2);
            if ($p > $i + 2 && !$this->c->crossesAtomStop($i, $p)) {
                $node = $this->node(NodeType::CriticComment, $i, $p + 2);
                $node->value = substr($t, $i + 2, $p - $i - 2);

                return $this->emit([self::NODE, $node, $i, $p + 2, true, null]);
            }

            return -1;
        }
        if (isset(Tables::BRACED_MARKS[$m]) && !Chars::isGlue(Chars::at($t, $i + 2))) {
            return $this->delim([self::DELIM, self::OPENER, $i, $i + 2, $m, 0]);
        }

        return -1;
    }

    /**
     * One space less at each end of a comment value (G-inline-1).
     *
     * @param string $v
     *
     * @return string
     */
    private static function trimOne(string $v): string
    {
        if (str_starts_with($v, ' ')) {
            $v = substr($v, 1);
        }

        return str_ends_with($v, ' ') ? substr($v, 0, -1) : $v;
    }

    /**
     * C2-I-057: a mark run before `}`; only the last mark and the brace are a closer.
     *
     * @param int $i
     *
     * @return int
     */
    private function closingBrace(int $i): int
    {
        $t = $this->t;
        if ($i === 0 || $i - 1 < $this->textStart) {
            return -1;
        }
        $m = $t[$i - 1];
        if (!isset(Tables::BRACED_MARKS[$m]) || isset(Tables::BARE_DELIMITERS[$m])) {
            return -1;
        }

        // C2-I-057: the marks before the last of a run stay text.
        return $this->delim([self::DELIM, self::CLOSER, $i - 1, $i + 1, $m, 0]);
    }

    /**
     * C2-I-046 to C2-I-050 for `*` and `/`, and their braced closers (C2-I-057).
     *
     * @param int $i
     *
     * @return int
     */
    private function bare(int $i): int
    {
        $t = $this->t;
        $m = $t[$i];
        $len = strspn($t, $m, $i);
        $after = $i + $len;
        if ($len >= 2) {
            if ($after < $this->n && $t[$after] === '}') {
                return $this->delim([self::DELIM, self::CLOSER, $after - 1, $after + 1, $m, 0]);
            }

            return $after;
        }
        if ($after < $this->n && $t[$after] === '}') {
            [$open, $close] = $this->flanks($i, $i + 1);
            // C2-I-057: without a braced opener this mark is bare, so later marks need the stack.
            $this->bareSeen[$m] = true;

            $flags = ($open ? self::CAN_OPEN : 0) | ($close ? self::CAN_CLOSE : 0) | self::FALLBACK;

            return $this->delim([self::DELIM, self::CLOSER, $i, $i + 2, $m, $flags]);
        }
        $c = $after < $this->n ? $t[$after] : '';
        if (($c === '' || $c === '{' || ord($c) >= 0x80) && Chars::isGlue($this->nextCp($i + 1))) {
            return $i + 1;
        }
        [$open, $close, $poison] = $this->flanks($i, $i + 1);
        if ($open && !isset($this->bareSeen[$m])) {
            $pair = $this->plainPair($i, $m);
            if ($pair >= 0) {
                return $pair;
            }
        }
        $this->bareSeen[$m] = true;

        $flags = ($open ? self::CAN_OPEN : 0) | ($close ? self::CAN_CLOSE : 0) | ($poison ? self::POISON : 0);

        return $this->delim([self::DELIM, self::BARE, $i, $i + 1, $m, $flags]);
    }

    /**
     * The delimiter pass's result for an opener whose content up to the next same mark is plain text and
     * whose mark is the first of its kind in the content: that mark closes it (C2-I-051, C2-I-053).
     *
     * @param int $i
     * @param string $m
     *
     * @return int The offset after the formed node, or -1 to take the general path.
     */
    private function plainPair(int $i, string $m): int
    {
        $t = $this->t;
        $j = $i + 1 + strcspn($t, self::SPECIALS, $i + 1);
        if ($j >= $this->n || $t[$j] !== $m || ($j + 1 < $this->n && ($t[$j + 1] === $m || $t[$j + 1] === '}'))) {
            return -1;
        }
        if ($this->depth + count($this->frames) + count($this->capDelims) + $this->depthTextNotes >= Tables::INLINE_DEPTH) {
            return -1;
        }
        $c = $j + 1 < $this->n ? $t[$j + 1] : '';
        if (($c === '' || $c === '{' || ord($c) >= 0x80) && Chars::isGlue($this->nextCp($j + 1))) {
            return -1;
        }
        if (!$this->flanks($j, $j + 1)[1]) {
            return -1;
        }
        $closed = $this->closedPair($m, $i, $j);
        if ($closed !== null) {
            return $this->emit([self::NODE, $closed, $i, $j + 1, true, null]);
        }
        $inner = new TokenList([[self::TEXT, substr($t, $i + 1, $j - $i - 1), $i + 1, $j, false]]);

        return $this->emit([self::NODE, $this->node(self::BARE_KINDS[$m], $i, $j + 1), $i, $j + 1, true, $inner]);
    }

    /**
     * C2-I-047, C2-I-048, C2-I-053: can open, can close, stands between two word characters.
     *
     * @param int $ts
     * @param int $te
     *
     * @return array{0: bool, 1: bool, 2: bool}
     */
    private function flanks(int $ts, int $te): array
    {
        $t = $this->t;
        $p = $ts > 0 ? $t[$ts - 1] : ' ';
        $q = $te < $this->n ? $t[$te] : ' ';
        if (ord($p) < 0x80 && ord($q) < 0x80 && $q !== '{' && $q !== '\\' && !isset($this->commentStart[$ts])) {
            // ASCII neighbors without a comment or an escaped space between: the same test, read directly.
            $pw = ctype_alnum($p);
            $nw = ctype_alnum($q);
            $ps = $p === ' ' || $p === "\t" || $p === "\n";
            $ns = $q === ' ' || $q === "\t" || $q === "\n";

            return [!$pw && !$ns, !$ps && !$nw, $pw && $nw];
        }
        $prev = $this->prevCp($ts);
        $next = $this->nextCp($te);
        $pw = Chars::isWord($prev);
        $nw = Chars::isWord($next);

        return [!$pw && !Chars::isSpace($next), !Chars::isSpace($prev) && !$nw, $pw && $nw];
    }

    /**
     * C2-I-023, C2-I-024.
     *
     * @param int $i
     *
     * @return int
     */
    private function lineComment(int $i): int
    {
        $t = $this->t;
        if ($this->lineBlock || $i + 1 >= $this->n || $t[$i + 1] !== '%') {
            return -1;
        }
        $prev = Chars::before($t, $i);
        if ($prev !== -1 && $prev !== 0x0A && !Chars::isSpace($prev)) {
            return -1;
        }
        if ($this->inImageAlt()) {
            return -1;
        }
        $start = $i;
        while ($start > $this->textStart && ($t[$start - 1] === ' ' || $t[$start - 1] === "\t")) {
            $start--;
        }
        $lineEnd = $this->lineEnd($i);
        $end = $lineEnd;
        $value = substr($t, $i + 2, $end - $i - 2);
        if ($value !== '' && $value[0] === ' ') {
            $value = substr($value, 1);
        }
        // G-inline-1: the value ends at the last character that is no space, an escaped space included.
        $value = rtrim($value, " \t");
        // G-inline-7: the line form owns the spaces at the end of its line.
        $srcEnd = $this->c->lineEnd($i);
        $node = $this->ctx->node(NodeType::Comment, $this->c->src($start), $srcEnd);
        $this->breakStart[$end] = $srcEnd;
        $node->variant = 'line';
        $node->value = $value;

        return $this->emit([self::NODE, $node, $start, $end, false, null]);
    }

    /**
     * C2-I-074, C2-I-024: an image's alt is source text, but an opener that forms no image leaves `%%` a comment.
     *
     * @return bool
     */
    private function inImageAlt(): bool
    {
        for ($k = count($this->frames) - 1; $k >= 0; $k--) {
            $frame = $this->frames[$k];
            if ($frame[0] !== self::F_IMAGE) {
                continue;
            }
            if ($this->formedImages === null) {
                $this->percentInImage = true;
                $starts = [];
                for (; $k >= 0; $k--) {
                    if ($this->frames[$k][0] === self::F_IMAGE) {
                        $starts[] = $this->frames[$k][2];
                    }
                }
                $this->percentImages[] = $starts;

                return true;
            }
            if (isset($this->formedImages[$frame[2]])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a `%%` the first scan read as alt source stands in no image that formed, so a scan that knows the formed
     * images reads it otherwise.
     *
     * @return bool
     */
    public function percentOutsideFormed(): bool
    {
        foreach ($this->percentImages as $starts) {
            $inside = false;
            foreach ($starts as $start) {
                if (isset($this->formed[$start])) {
                    $inside = true;

                    break;
                }
            }
            if (!$inside) {
                return true;
            }
        }

        return false;
    }
}
