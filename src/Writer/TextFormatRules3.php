<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\Text as ReadonlyText;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\AttributeParser;
use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Generated\WriterDelimiters as Marks;
use MarkupCarve\Carve\Generated\WriterInline as Atom;
use MarkupCarve\Carve\Generated\WriterPositions as Position;
use MarkupCarve\Carve\Inline\Scanner;

/**
 * @internal
 */
trait TextFormatRules3
{
    /**
     * @var array<\MarkupCarve\Carve\Ast\NodeType>
     */
    private const KINDS_EMPHASIS_STRONG = [NodeType::Emphasis, NodeType::Strong];

    /**
     * @param array<int, array{int, int}> $closerCounts
     * @param array<int, true> $labelSizes
     * @param int $at
     * @param int $nonspace
     * @param int $runs
     *
     * @return void
     */
    protected static function recordCloser(array &$closerCounts, array $labelSizes, int $at, int $nonspace, int $runs): void
    {
        if ($labelSizes !== []) {
            $closerCounts[$at] = [$nonspace, $runs];
        }
    }

    /**
     * The byte length after C2-I-079 folding, without making the candidate substring.
     *
     * @param string $flat
     * @param int $open
     * @param int $close
     * @param int $nonspace
     * @param int $runs
     * @param array<int, array{int, int}> $closerCounts
     *
     * @return int
     */
    protected static function foldedSize(string $flat, int $open, int $close, int $nonspace, int $runs, array $closerCounts): int
    {
        if ($close === PHP_INT_MAX || $closerCounts === []) {
            return -1;
        }
        $atClose = $closerCounts[$close];
        $bytes = $nonspace - $atClose[0] - 1;
        $spaces = $runs - $atClose[1];
        $spaces -= in_array($flat[$open + 1] ?? '', [' ', "\t", "\n"], true) ? 1 : 0;
        $spaces -= in_array($flat[$close - 1] ?? '', [' ', "\t", "\n"], true) ? 1 : 0;

        return $bytes + max(0, $spaces);
    }

    protected static function countFoldedByte(string $ch, int &$nonspace, int &$runs, bool &$nextIsSpace): void
    {
        $space = $ch === ' ' || $ch === "\t" || $ch === "\n";
        if ($space) {
            if (!$nextIsSpace) {
                $runs++;
            }
        } else {
            $nonspace++;
        }
        $nextIsSpace = $space;
    }

    /**
     * C2-W-088, C2-W-125 case five: read bare, the escaped `]` of these links closes the link's opener, and the link's
     * closer then pairs with the nearest text `[` before it, each such `[` in turn, as carve-js plans it. Only inline
     * links whose text holds no other bracket and no node, and no `[` or `{` behind the `]`; the rest stays undecided.
     *
     * @param \MarkupCarve\Carve\Writer\Context $c
     *
     * @return array<int, true>
     */
    protected function caseFiveLinks(Context $c): array
    {
        $out = [];
        foreach ($c->flatTypes as $at => $type) {
            $node = $c->flatNodes[$at] ?? null;
            if (
                $type !== NodeType::Link || (!$node instanceof Node)
                || $this->read->has($node, 'key') || !$this->read->has($node, 'href')
            ) {
                continue;
            }
            $text = '';
            foreach ($this->read->childList($node) as $child) {
                $value = $child instanceof ReadonlyText ? $this->read->string($child, 'value') : null;
                if ($value === null) {
                    continue 2;
                }
                $text .= $value;
            }
            $close = strpos($text, Atom::CLOSE);
            if (
                $close !== false && !str_contains($text, Atom::OPEN) && strpos($text, Atom::CLOSE, $close + 1) === false
                && !str_starts_with($text, Atom::CARET) && !in_array($text[$close + 1] ?? '', [Atom::OPEN, Marks::LBRACE], true)
            ) {
                $out[$at] = true;
            }
        }

        return $out;
    }

    /**
     * A text `[` that no caret, `!`, backslash or inline extension name before it turns into another construct.
     */
    protected static function plainOpener(string $flat, int $k): bool
    {
        if ($k === 0) {
            return true;
        }
        if (str_contains("^!\\\0", $flat[$k - 1])) {
            return false;
        }
        $name = strspn(strrev(substr($flat, max(0, $k - 64), min($k, 64))), Tables::SIGIL_INLINE_EXTENSION_REST);

        return $name === 0 || ($flat[$k - $name - 1] ?? Atom::COLON) !== Atom::COLON;
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Context $c
     *
     * @return array<int, true> The offsets of the flattened leaf that stand for a node no bracket pairs into.
     */
    protected function sealed(Context $c): array
    {
        $out = [];
        foreach ($c->flatTypes as $at => $type) {
            $node = $c->flatNodes[$at] ?? null;
            if (
                isset($c->flatAtoms[$at]) || (($node instanceof Node) && !$this->read->has($node, 'attrs')
                && (
                    ($type !== null && isset(self::SEALED[$type->value]) && !$this->openComment($node))
                    || !$this->read->textHolds($node, ']')
                ))
            ) {
                $out[$at] = true;
            }
        }

        return $out;
    }

    /**
     * C2-I-074: a line comment runs to the line end as the bare parse reads it, so a `]` in it can close a bracket
     * before it.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     */
    protected function openComment(Node $node): bool
    {
        return $node instanceof Comment && $this->read->string($node, 'form') === 'line';
    }

    /**
     * The flattened leaf from the brace at `$at` up to the first `}` outside quotes, where an attribute block would end,
     * each atom and node as written (C2-I-005: a smart quote or a code span stands in the block as its spelling).
     */
    protected function spelledFrom(Context $c, int $at): string
    {
        $flat = (string)$c->flat;
        $out = '';
        $quote = '';
        $check = 1;
        for ($n = strlen($flat); $at < $n && $flat[$at] !== "\n"; $at++) {
            $part = $flat[$at] === "\0" ? $c->flatAtoms[$at] ?? $this->nodeOnLine($at, $c) ?? "\0" : $flat[$at];
            $out .= $part;
            for ($k = 0, $m = strlen($part); $k < $m; $k++) {
                $ch = $part[$k];
                if ($ch === Atom::ESCAPE) {
                    $k++;

                    continue;
                }
                if ($quote === '' && $ch === Marks::RBRACE) {
                    return $out;
                }
                if (isset(Marks::ATTRIBUTE_QUOTES[$ch])) {
                    $quote = $quote === '' ? $ch : ($quote === $ch ? '' : $quote);
                }
            }
            // C2-W-010: a block that already failed inside the spelling fails on any longer one, so stop there.
            if (strlen($out) >= $check) {
                if (AttributeParser::read($out, 0, strlen($out), new Attrs()) === AttributeParser::FAILED) {
                    return $out;
                }
                $check = 2 * strlen($out);
            }
        }

        return $out;
    }

    /**
     * Whether a brace at the start of a span text behind a node takes a backslash: before a bare opener of a mark a later
     * node may close, or where it can open the node's attribute block.
     *
     * @param string $next
     * @param string|null $later
     * @param array<mixed> $behind The nodes behind the text.
     */
    protected function escapedBehindNode(string $next, ?string $later, array $behind): bool
    {
        return ($later === null && (isset(Tables::BARE_DELIMITERS[$next]))) || $this->mayOpenBlock($next, $behind[0] ?? null);
    }

    /**
     * C2-I-036: whether a brace before `$next` can open an attribute block. At the end of the text the node behind
     * writes the next character; emphasis and strong start with `/`, `*` or `{`, which start no block.
     *
     * @param string $next
     * @param mixed $node The node behind the text.
     */
    protected function mayOpenBlock(string $next, mixed $node): bool
    {
        if ($next === '') {
            return !$node instanceof Node
                || !$this->read->isAny($node, self::KINDS_EMPHASIS_STRONG);
        }

        return str_contains(' }#.:', $next) || strspn($next, Tables::ATTR_KEY_FIRST) === 1;
    }

    /**
     * C2-W-096: a brace whose block reads on into the span's closer keeps the span from forming. Its backslash is that
     * of C2-W-125 case one, which gives no kind (C2-W-088).
     */
    protected static function blockTakesSpanCloser(string $probe, Context $c): bool
    {
        if (AttributeParser::readRun($probe, 0, strlen($probe), new Attrs()) < 0) {
            return false;
        }
        $c->gluedBrace = true;
        $c->gluedNode = false;

        return true;
    }

    /**
     * C2-I-057, C2-W-125 case one: whether the brace at `$i` stands glued before the closer of its own span: it ends
     * the text with no node behind, and reads on into that closer, or it stands before the last character, the span's
     * mark, and its opener takes the closer holding nothing.
     *
     * @param string $value
     * @param int $i
     * @param array{0: string, 1: bool, 2: bool, 3: bool, 4: int, 5: array<int, \MarkupCarve\Carve\Ast\Node>, 6: int} $span
     * @param string $later The texts behind the text, '' where no node stands behind it.
     */
    protected static function gluedBeforeOwnCloser(string $value, int $i, array $span, string $later): bool
    {
        $next = $value[$i + 1] ?? '';
        if ($later !== '') {
            return false;
        }
        if ($next === '') {
            return true;
        }
        if ($next !== $span[0] || $i + 2 !== strlen($value)) {
            return false;
        }

        // C2-I-055: behind a braced opener of the same mark the brace is that opener's content, not glued to the closer.
        return isset(Tables::BARE_DELIMITERS[$next]) ? $span[3]
            : $next !== Marks::COMMENT && ($i < 2 || $value[$i - 1] !== $next || $value[$i - 2] !== Marks::LBRACE);
    }

    /**
     * C2-I-043, C2-I-057: whether `$rest` starts with an empty pair `{//}`, which takes its own closer and forms
     * nothing whatever stands around it, unless it reads as an attribute block of a node before it (C2-I-036).
     */
    protected static function emptyPairAt(string $rest, bool $afterNode): bool
    {
        $pair = substr($rest, 0, Position::EMPTY_PAIR_WIDTH);

        return isset(Position::EMPTY_PAIRS[$pair])
            && (!$afterNode || AttributeParser::readRun($pair, 0, Position::EMPTY_PAIR_WIDTH, new Attrs()) < 0);
    }

    /**
     * The texts of the siblings behind a span text, led by `\0`, where a brace before `/` or `*` reads its closer; ''
     * without siblings behind, and null where a sibling spells that mark bare or the brace opens another mark.
     *
     * @param array{0: string, 1: bool, 2: bool, 3: bool, 4: int, 5: array<int, \MarkupCarve\Carve\Ast\Node>, 6: int} $span
     * @param string $next
     */
    protected static function laterSpanText(array $span, string $next): ?string
    {
        if (!$span[1]) {
            return '';
        }
        if (!isset(Tables::BARE_DELIMITERS[$next])) {
            return null;
        }
        $text = Inline::laterOpenText(array_slice($span[5], $span[6]), $next);

        return $text === null ? null : "\0" . $text;
    }

    /**
     * The closer facts of a leaf, found once: the flat offsets of its atoms and the growth of the leaf as written behind
     * each, where an atom is its spelling and every other node one `\0`; the last closer of each mark in the written
     * leaf; and the last node that may supply a closer of each mark itself. A later atom is read with its spelling.
     * Text inside another node writes its openers with a backslash and its closers bare, so another node supplies one
     * by a closer in its text outside brackets, by the bare closing mark of emphasis or strong before a `}` of text, or
     * by the raw body of an editorial comment. For `{#` and
     * `{%` the body is raw, so a comment or any node that holds the mark may supply it.
     *
     * @param string $flat
     * @param \MarkupCarve\Carve\Writer\Context $c
     *
     * @return array{0: array<int>, 1: array<int>, 2: array<string, int>, 3: array<string, int>, 4: array<string, int>, 5: string}
     */
    protected function closers(string $flat, Context $c): array
    {
        $marks = str_split(self::MARKS);
        $written = '';
        $offsets = [];
        $shifts = [];
        $shift = 0;
        $forced = [];
        $opened = [];
        $k = 0;
        $end = strlen($flat);
        while ($k < $end) {
            $node = strpos($flat, "\0", $k);
            if ($node === false) {
                $written .= substr($flat, $k);

                break;
            }
            $written .= substr($flat, $k, $node - $k);
            $k = $node + 1;
            if (isset($c->flatAtoms[$node])) {
                $written .= $c->flatAtoms[$node];
                $shift += strlen($c->flatAtoms[$node]) - 1;
                $offsets[] = $node;
                $shifts[] = $shift;

                continue;
            }
            $written .= "\0";
            $type = $c->flatTypes[$node] ?? null;
            $typeName = $type->value ?? '';
            $flatNode = $c->flatNodes[$node] ?? null;
            $held = $flatNode === null ? '' : Inline::strings($flatNode);
            $bare = ($flat[$k] ?? '') === Marks::RBRACE ? Inline::bareMark($typeName) : null;
            $opened[$flatNode === null ? '' : $this->openingCloser($flatNode)] = $node;
            foreach ($marks as $mark) {
                $raw = str_contains(Marks::COMMENTS, $mark);
                $supplies = !Inline::known($typeName)
                    || ($mark === Marks::COMMENT && $type === NodeType::Comment)
                    || ($mark === Marks::EDITORIAL && $type === NodeType::CriticComment)
                    || ($raw && (str_contains($held, $mark . Marks::RBRACE)
                        || ($flatNode !== null && str_contains(BraceBlock::of($flatNode), $mark . Marks::RBRACE))))
                    || (!$raw && $type !== NodeType::CriticComment
                        && $flatNode !== null && self::lastCloser(Inline::openText($flatNode, $mark), $mark) >= 0);
                if ($supplies) {
                    $forced[$mark] = $node;
                } elseif ($bare === $mark) {
                    // Its bare closing mark before a `}` closes only where the node is written bare: the read-back decides.
                    $opened[$mark] = $node;
                }
            }
        }
        $closes = [];
        foreach ($marks as $mark) {
            $closes[$mark] = self::lastCloser($written, $mark);
        }

        return [$offsets, $shifts, $closes, $forced, $opened, $written];
    }

    /**
     * The offset of the last closer of `$mark` in the written leaf, or -1. C2-I-043: in `{/}` the mark belongs to the
     * opener, and in `{//}` the closer holds no character, so that `/}` closes nothing. A comment needs none, so `{%%}` is
     * one, and its body is raw, so the `%}` of a `{%}` closes a comment opened before it.
     */
    protected static function lastCloser(string $written, string $mark): int
    {
        $at = strrpos($written, $mark . Marks::RBRACE);
        while (
            $mark !== Marks::COMMENT && $at !== false && $at > 0
            && ($written[$at - 1] === Marks::LBRACE
                || ($at > 1 && $written[$at - 1] === $mark && $written[$at - 2] === Marks::LBRACE))
        ) {
            $at = $at > 1 ? strrpos($written, $mark . Marks::RBRACE, $at - 2 - strlen($written)) : false;
        }

        return $at === false ? -1 : $at;
    }

    /**
     * The bare opening mark of emphasis or strong whose text starts with `}`, which spells a closer of that mark, or ''.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     *
     * @return string
     */
    protected function openingCloser(Node $node): string
    {
        $lead = $this->read->childList($node)[0] ?? null;
        $value = $lead instanceof ReadonlyText ? $this->read->string($lead, 'value') : null;
        if ($value === null) {
            return '';
        }

        return str_starts_with($value, Marks::RBRACE)
            ? (string)Inline::bareMark(Kinds::name($node)) : '';
    }

    /**
     * The offset in the written leaf of the flat offset `$at`.
     *
     * @param int $at
     * @param array<int> $offsets The flat offsets of the atoms, ascending.
     * @param array<int> $shifts The growth of the written leaf behind each of them.
     *
     * @return int
     */
    protected static function writtenAt(int $at, array $offsets, array $shifts): int
    {
        $low = 0;
        $high = count($offsets);
        while ($low < $high) {
            $mid = ($low + $high) >> 1;
            if ($offsets[$mid] < $at) {
                $low = $mid + 1;
            } else {
                $high = $mid;
            }
        }

        return $at + ($low > 0 ? $shifts[$low - 1] : 0);
    }

    /**
     * Whether a `}` stands in the spelling of the node at `$node` or in the leaf behind it on its line.
     */
    protected function closeAtOrBehind(string $flat, int $node, int $end, Context $c): bool
    {
        return str_contains(substr($flat, $node + 1, $end - $node - 1), Marks::RBRACE)
            || str_contains($this->nodeOnLine($node, $c) ?? Marks::RBRACE, Marks::RBRACE);
    }

    /**
     * The run with the atoms from `$node` on and the text between them, and the node it stops at; null once no text
     * behind the run completes an attribute block.
     *
     * @param string $run
     * @param string $flat
     * @param int $node
     * @param int $end
     * @param \MarkupCarve\Carve\Writer\Context $c
     *
     * @return array{string, int|false}|null
     */
    protected static function withAtoms(string $run, string $flat, int $node, int $end, Context $c): ?array
    {
        $tested = 0;
        while ($node !== false && $node < $end && isset($c->flatAtoms[$node])) {
            // Each test reads the whole run, so the next one waits until it has doubled.
            if (strlen($run) >= 2 * $tested) {
                if (AttributeParser::readRun($run, 0, strlen($run), new Attrs()) === AttributeParser::FAILED) {
                    return null;
                }
                $tested = strlen($run);
            }
            $next = strpos($flat, "\0", $node + 1);
            $stop = $next === false || $next > $end ? $end : $next;
            $run .= $c->flatAtoms[$node] . self::asWritten(substr($flat, $node + 1, $stop - $node - 1));
            $node = $stop < $end ? $stop : false;
        }

        return [$run, $node];
    }

    /**
     * Text as the attribute test sees it once written: a backslash and the characters of `ALWAYS` take a backslash.
     *
     * @param string $text
     *
     * @return string
     */
    protected static function asWritten(string $text): string
    {
        return addcslashes(str_replace('\\', '\\\\', $text), self::ALWAYS);
    }

    /**
     * A hard break ends the line with its backslash (C2-B-166, C2-B-167: such a line is no row), and with none in a
     * hard-break block, which writes its breaks bare before more content (C2-A-068).
     */
    protected static function hardBreakTail(string $value, Context $c): ?string
    {
        $flat = (string)$c->flat;
        $at = $c->here + strlen($value);
        if (($flat[$at] ?? '') !== "\n") {
            return null;
        }

        return $c->bareBreaks && $at + 1 < strlen($flat) ? '' : '\\';
    }

    protected static function gluedSigil(string $ch, int $next): bool
    {
        return $next >= 0 && $next < 128 && isset(Atom::GLUED[$ch . chr($next)]);
    }

    /**
     * C2-I-117: `+-` next to another `+` or `-` of the same text stays text.
     *
     * @param string $value
     * @param int $i
     * @param \MarkupCarve\Carve\Writer\Context $c
     * @param int $next
     *
     * @return bool
     */
    protected static function plusMinusNeighbor(string $value, int $i, Context $c, int $next): bool
    {
        if ($i > 0 && ($value[$i - 1] === Atom::PLUS || $value[$i - 1] === Atom::HYPHEN)) {
            return true;
        }
        $third = substr(self::ahead($value, $i, 3, $c, $next), 2);

        return $third === Atom::PLUS || $third === Atom::HYPHEN;
    }

    /**
     * C2-W-095: a short or long arrow can continue into the spelling of the next atom (C2-I-115).
     *
     * @param string $value
     * @param int $i
     * @param int $after
     * @param int $next
     * @param \MarkupCarve\Carve\Writer\Context $c
     *
     * @return bool
     */
    protected static function angle(string $value, int $i, int $after, int $next, Context $c): bool
    {
        if ($after === Atom::HYPHEN_CODE || $after === Atom::EQUALS_CODE) {
            // The angle would absorb a dash or a right arrow. Even an overlong shaft would turn the dashes into text.
            if ($c->nextSmart !== '' && $i + 1 === strlen($value)) {
                return true;
            }
            $bars = $c->here < 0 && $c->nextSmart !== ''
                ? substr($value, $i + 1, Atom::ARROW_MAX + 1) . $c->nextSmart
                : self::ahead($value, $i + 1, Atom::ARROW_MAX + 1, $c, $next);
            $length = strspn($bars, chr($after));

            return $length >= Atom::DASH_MIN && $length <= Atom::ARROW_MAX;
        }

        return ($after === Atom::XREF_CODES[1] || ($after >= 0 && $after < 0x80
            && ctype_alnum(chr($after)))) && self::angleOpens($value, $i, $next, $c);
    }

    /**
     * C2-I-073, C2-I-096, C2-I-122 to C2-I-124: the `<` opens an autolink or a cross-reference. A body that runs to the
     * end of the text may go on behind it, so that `<` keeps the backslash unless nothing follows.
     *
     * @param string $value
     * @param int $i
     * @param int $next The character after the text.
     * @param \MarkupCarve\Carve\Writer\Context $c
     *
     * @return bool
     */
    protected static function angleOpens(string $value, int $i, int $next, Context $c): bool
    {
        $rest = substr($value, $i + 1);
        $xref = str_starts_with($rest, substr(Atom::XREF, 1));
        $length = strcspn($rest, $xref ? "> \n" : "> \t\n<");
        if ($length >= strlen($rest)) {
            $atEnd = $c->here >= 0 && $c->here + strlen($value) >= strlen((string)$c->flat);
            if ($atEnd && !$c->inBracket) {
                return false;
            }
            // The leaf of a bracket ends at its `]`, which a URL body can run through.
            $following = $atEnd ? ']' : self::ahead($value, strlen($value), 1, $c, $next);
            if ($following !== Atom::ANGLE_END) {
                return $following === '' || self::bodyStarts($rest . $following);
            }
        } elseif ($rest[$length] !== Atom::ANGLE_END) {
            return false;
        }
        $body = substr($rest, 0, $length);
        if ($xref) {
            return strlen($body) > 2;
        }

        return Scanner::isUrl($body) || Scanner::isEmail($body);
    }
}
