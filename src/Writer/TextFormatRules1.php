<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\AttributeParser;
use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Block\LineShapes;
use MarkupCarve\Carve\Generated\WriterTables;
use MarkupCarve\Carve\Inline\Chars;

/**
 * @internal
 */
trait TextFormatRules1
{
    protected static function unchangedText(string $value, Context $c): bool
    {
        return $value === '' || ((!$c->lineStart || ctype_alpha($value[0])) && strpbrk($value, self::PUNCT) === false);
    }

    public static function isPunct(string $c): bool
    {
        return $c !== '' && strlen($c) === 1 && str_contains(self::PUNCT, $c);
    }

    /**
     * Expand a reported hash kind in a single text leaf from its first write. The existing spelling is checked
     * against the escape map before reuse, so a text with another spelling still takes the ordinary round.
     *
     * @return array{string, array<int, true>}|null
     */
    // Both loops retain the ordered escape choices of the writer.

    public static function expandedHashKind(string $value, string $written, Context $c): ?array
    {
        $expanded = '';
        $added = [];
        $escapes = array_keys(array_filter($c->escapedAt));
        if (strlen($written) !== strlen($value) + count($escapes)) {
            return null;
        }
        $escapeIndex = 0;
        $from = 0;
        for ($i = strpos($value, '#'); $i !== false; $i = strpos($value, '#', $i + 1)) {
            while (isset($escapes[$escapeIndex]) && $escapes[$escapeIndex] < $i) {
                $escapeIndex++;
            }
            if (isset($c->escapedAt[$i]) && $c->escapedAt[$i] === true) {
                continue;
            }
            if ($i > 0 && $value[$i - 1] === '#') {
                continue;
            }
            $writtenAt = $i + $escapeIndex;
            if (($written[$writtenAt] ?? '') !== '#') {
                return null;
            }
            $expanded .= substr($written, $from, $writtenAt - $from) . '\\';
            $from = $writtenAt;
            $added[$i] = true;
        }
        if ($added === []) {
            return null;
        }
        $expanded .= substr($written, $from);
        foreach ($added as $i => $_) {
            $c->escapedAt[$i] = true;
        }

        return [$expanded, $added];
    }

    /**
     * @template T
     *
     * @param array<int, T> $offsets
     * @param int $by
     *
     * @return array<int, T>
     */
    protected static function shifted(array $offsets, int $by): array
    {
        $out = [];
        foreach ($offsets as $at => $value) {
            $out[$at + $by] = $value;
        }

        return $out;
    }

    /**
     * Whether the line the text opens is a colon run, with blanks behind it only, that closes the fenced block the
     * paragraph stands in directly. Not in a block of hard-break lines: there the kind rounds escape the line openers.
     */
    protected static function closerLine(Context $c): bool
    {
        $line = rtrim($c->openedLine ?? '', " \t");

        return $c->owner === 'fenced' && !$c->inQuote && !$c->bareBreaks && $c->fenceRun >= 3 && strlen($line) >= $c->fenceRun
            && strspn($line, ':') === strlen($line);
    }

    protected static function afterByte(string $value, int $i, int $n, int $next): int
    {
        if ($i + 1 < $n) {
            $after = ord($value[$i + 1]);
            if ($after >= 0x80) {
                return Chars::at($value, $i + 1);
            }

            return $after;
        }

        return $next;
    }

    protected static function copyInnerColons(
        string $value,
        int &$i,
        int $prev,
        int $marks,
        int $lineOpener,
        Context $c,
        string &$out,
    ): bool {
        $last = self::innerColons($value, $i, $prev, [$marks, $lineOpener], $c->pairEscapes);
        if ($last < $i) {
            return false;
        }
        for ($at = $i; $at <= $last; $at++) {
            $c->escapedAt[$at] = false;
        }
        $out .= str_repeat(':', $last - $i + 1);
        $i = $last;

        return true;
    }

    protected static function copyLiteralBlock(string $value, int &$i, int $lineEnd, Context $c, string &$out, int &$prev): bool
    {
        $end = self::literalBlockEnd($value, $i, false, $lineEnd);
        if ($end <= $i || self::pairEscapeIn($c->pairEscapes, $i, $end)) {
            return false;
        }
        for ($at = $i; $at < $end; $at++) {
            $c->escapedAt[$at] = false;
        }
        $out .= substr($value, $i, $end - $i);
        $prev = 0x7D;
        $i = $end - 1;

        return true;
    }

    /**
     * C2-W-146: whether a mark between `$from` and `$to` takes a backslash for a pair rule of lint, which an attribute
     * block copied whole would leave bare.
     *
     * @param array<int, bool> $pairEscapes
     * @param int $from
     * @param int $to
     */
    protected static function pairEscapeIn(array $pairEscapes, int $from, int $to): bool
    {
        if ($pairEscapes === []) {
            return false;
        }
        // The range is the block `literalBlockEnd()` has just read, so the scan stays within its cost.
        for ($at = $from + 1; $at < $to; $at++) {
            if (isset($pairEscapes[$at])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether `needs()` escaped the last character for C2-W-125 case one, a brace glued before a node.
     */
    protected static function gluedBrace(Context $c): bool
    {
        return $c->gluedBrace;
    }

    /**
     * C2-I-005, C2-I-035: a valid attribute block of text behind no host is literal text, read whole, so nothing in it
     * takes a backslash. The end of the block that the bare brace at `$i` opens on its line, or -1.
     *
     * @param string $value
     * @param int $i
     * @param bool $empty Whether an empty block counts.
     * @param int|null $lineEnd The known end of the current line.
     *
     * @return int
     */
    protected static function literalBlockEnd(string $value, int $i, bool $empty = false, ?int $lineEnd = null): int
    {
        $close = strpos($value, '}', $i + 1);
        if ($close === false) {
            return -1;
        }
        $line = $lineEnd ?? strpos($value, "\n", $i);
        $end = AttributeParser::read($value, $i, $line === false ? strlen($value) : $line, new Attrs());

        return $end > 0 && ($empty || !AttributeParser::$lastEmpty) ? $end : -1;
    }

    /**
     * C2-I-093, C2-I-094: a colon between two colons opens nothing and is no potential opener of its kind. The last
     * offset of the colons from `$i` on that stand so, before the first offset a mark, a line opener or a pair escape
     * takes; below `$i` when there is none.
     *
     * @param string $value
     * @param int $i
     * @param int $prev
     * @param array<int> $taken
     * @param array<int, mixed> $pairEscapes
     *
     * @return int
     */
    protected static function innerColons(string $value, int $i, int $prev, array $taken, array $pairEscapes): int
    {
        // At the start of the text the colon before it belongs to another node (C2-W-095).
        if ($i === 0 || $prev !== 0x3A) {
            return -1;
        }
        $last = $i + strspn($value, ':', $i) - 2;
        foreach ($taken as $at) {
            if ($at >= $i && $at <= $last) {
                $last = $at - 1;
            }
        }
        for ($at = $i; $at <= $last; $at++) {
            if (isset($pairEscapes[$at])) {
                return $at - 1;
            }
        }

        return $last;
    }

    /**
     * C2-W-088: the kind of an escaped opener: its character, a braced opener with its mark, the second hyphen of a
     * run, or the line kind of a block opener.
     */
    protected static function kindOf(string $value, int $i, bool $line, int $after): string
    {
        $ch = $value[$i];
        if ($line && !self::taskBox($value, $i)) {
            // The second hyphen of a hyphen run and the delimiter of an ordered marker stand for the line.
            return 'line' . ($ch === '-' || ctype_punct($value[0]) ? $value[0] : $ch);
        }
        if ($ch === '{' && $after > 0 && $after < 0x80 && self::isPunct(chr($after))) {
            return '{' . chr($after);
        }

        return $ch === '-' ? '--' : $ch;
    }

    /**
     * C2-W-088: a task box at the start of an item's text reports the kind `[`.
     */
    protected static function taskBox(string $value, int $i): bool
    {
        return preg_match('~\G\[[ xX_/!\->?]\](?:$|[ \t])~', $value, $m, 0, $i) === 1;
    }

    /**
     * C2-W-088: a place where an opener of a kind of the leaf stands unescaped.
     */
    protected static function potential(string $value, int $i, int $prev, int $after, Context $c, int $lineOpener): bool
    {
        $ch = $value[$i];
        // A literal backslash has only the neighbor rule in needs(). A kind
        // elsewhere in the leaf cannot turn one before a letter into an escape.
        if ($ch === '\\') {
            return false;
        }
        if ($lineOpener === $i) {
            return true;
        }

        return match (true) {
            $ch === '{' => ($after > 0 && $after < 0x80 && isset($c->kinds['{' . chr($after)]))
                || (isset($c->kinds['{']) && $prev !== 0x7B),
            $ch === '-' => isset($c->kinds['--']) && self::secondHyphen($value, $i, $prev, $c),
            // C2-I-055: the mark of a braced opener before the text makes no run with it.
            $ch === '/' || $ch === '*' => isset($c->kinds[$ch]) && ($prev !== ord($ch) || ($i === 0 && !$c->afterText))
                && ($value[$i + 1] ?? '') !== $ch
                && !Chars::isWord($prev) && !Chars::isSpace($after),
            // C2-W-125 case five: a `]` closes only inside a bracketed node, so outside one it is no potential closer.
            $ch === ']' => $c->inBracket && isset($c->kinds[']']) && ($prev !== 0x5D || ($i === 0 && !$c->afterText)),
            default => isset($c->kinds[$ch]) && ($prev !== ord($ch) || ($i === 0 && !$c->afterText)),
        };
    }

    /**
     * C2-W-088: the second hyphen of a run of unescaped hyphens.
     */
    protected static function secondHyphen(string $value, int $i, int $prev, Context $c): bool
    {
        if ($i === 0) {
            return $prev === 0x2D && $c->hyphensBefore === 1;
        }
        if ($value[$i - 1] !== '-' || ($c->escapedAt[$i - 1] ?? false)) {
            return false;
        }
        if ($i === 1) {
            return $c->last !== 0x2D || $c->lineStart;
        }

        return $value[$i - 2] !== '-' || ($c->escapedAt[$i - 2] ?? false);
    }

    /**
     * C2-W-088, C2-W-090: where a line of the leaf with a reported line kind takes its escape: the first character,
     * the second hyphen of a hyphen run, or the delimiter of an ordered marker; -1 for none.
     */
    protected static function lineOpenerAt(string $value, Context $c): int
    {
        $first = $value[0];
        if (isset($c->kinds['line' . $first])) {
            return $first === '-' && ($value[1] ?? '') === '-' ? 1 : 0;
        }
        $at = strspn($value, '0123456789abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ');
        $delimiter = $value[$at] ?? '';

        return $at > 0 && $at <= 9 && $delimiter !== '' && str_contains(WriterTables::ORDERED_DELIMITERS, $delimiter)
            && isset($c->kinds['line' . $delimiter]) ? $at : -1;
    }

    /**
     * C2-W-088: the backtick runs in the spelling of the verbatim nodes behind the text, at offsets past its end. A
     * rest of the text's runs can pair with the opening run of such a node, which takes no escape. None where the
     * text has no place in the leaf or a later text holds a backtick.
     *
     * @param string $value
     * @param \MarkupCarve\Carve\Writer\Context $c
     *
     * @return array<array{int, int}>
     */
    protected function verbatimRunsBehind(string $value, Context $c): array
    {
        $flat = (string)$c->flat;
        $from = $c->here + strlen($value);
        if ($c->here < 0 || str_contains(str_replace("\0", '', substr($flat, $from)), '`')) {
            return [];
        }
        $runs = [];
        $at = strlen($value) + 1;
        foreach ($c->flatTypes as $offset => $type) {
            if ($offset < $from || !in_array($type, self::TICK_ATOMS, true)) {
                continue;
            }
            $code = $this->read->string($c->flatNodes[$offset] ?? null, 'value');
            if (!is_string($code)) {
                return [];
            }
            preg_match_all('/`+/', Inline::codeSpan($code), $matches);
            foreach ($matches[0] as $run) {
                $runs[] = [$at, strlen($run)];
                $at += strlen($run) + 1;
            }
        }

        return $runs;
    }

    /**
     * C2-W-092, C2-W-088: the backtick that a line opener or an opener behind a marker takes, or -1.
     *
     * @param string $value
     * @param \MarkupCarve\Carve\Writer\Context $c
     * @param int $marks
     *
     * @return int
     */
    protected static function leadTick(string $value, Context $c, int $marks): int
    {
        $lead = $marks >= 0 && $value[$marks] === '`' ? $marks : -1;
        foreach (array_keys($c->behindMarker) as $at) {
            $lead = $value[$at] === '`' ? $at : $lead;
        }

        return $lead;
    }

    /**
     * @param array<int, array{string, int}> $owners
     * @param int $at
     * @param int $length
     *
     * @return array<int, array{string, int}>
     */
    protected static function ownedTicks(array $owners, int $at, int $length): array
    {
        $owned = [];
        for ($k = $at; $k < $at + $length; $k++) {
            if (isset($owners[$k])) {
                $owned[$k] = $owners[$k];
            }
        }

        return $owned;
    }

    /**
     * Appends the text of `$nodes` to `$flat`, a break as a line feed and other markup as `\1`, and records the text
     * and offset of each backtick. False where a verbatim node or another node that holds a backtick stands in it.
     *
     * @param array<mixed> $nodes
     * @param string $path
     * @param string $flat
     * @param array<int, array{string, int}> $owners
     * @param bool $atoms Whether a code span, math or literal node stands in by its spelling, whose ticks have no owner.
     * @param array<int, true> $shielded
     * @param array<array{int, int}> $atomSpans The offsets of the first and past the last tick of each such spelling.
     * @param array<int, true> $tails The ticks of link tails, which close a run of the text and open none.
     *
     * @return bool
     */
    protected function planNodes(
        array $nodes,
        string $path,
        string &$flat,
        array &$owners,
        bool $atoms = false,
        array &$shielded = [],
        array &$atomSpans = [],
        array &$tails = [],
    ): bool {
        foreach ($nodes as $k => $node) {
            if (!$node instanceof \MarkupCarve\Carve\Ast\Node && !is_array($node)) {
                continue;
            }
            $type = $this->read->kind($node);
            $value = $this->read->string($node, 'value');
            if ($type === NodeType::Text && $value !== null) {
                self::shieldTicks($value, strlen($flat), $flat !== '' && $flat[-1] === "\1", $shielded);
                for ($i = strpos($value, '`'); $i !== false; $i = strpos($value, '`', $i + 1)) {
                    $owners[strlen($flat) + $i] = [$path . '/' . $k, $i];
                }
                $flat .= $value;
            } elseif ($type === NodeType::SoftBreak || $type === NodeType::HardBreak) {
                $flat .= "\n";
            } elseif ($type instanceof NodeType && isset(self::PLAN_SPANS[$type->value]) && $this->read->children($node) !== null) {
                $children = $this->read->childList($node);
                if (!$this->planSpan($node, $children, $path . '/' . $k, $flat, $owners, $atoms, $shielded, $atomSpans, $tails)) {
                    return false;
                }
            } elseif ($type === NodeType::Image && $atoms) {
                if (!$this->appendPlannedImage($node, $flat, $tails)) {
                    return false;
                }
            } elseif ($atoms && $this->plannedAtom($node) !== null) {
                $spelled = (string)$this->plannedAtom($node);
                $atomSpans[] = [strlen($flat) + (int)strpos($spelled, '`'), strlen($flat) + (int)strrpos($spelled, '`') + 1];
                $flat .= $spelled;
            } elseif (in_array($type, self::TICK_ATOMS, true) || Inline::holds($node, '`')) {
                return false;
            } else {
                $flat .= "\1";
            }
        }

        return true;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node|array<mixed> $node
     * @param string $flat
     * @param array<int, true> $tails
     */
    protected function appendPlannedImage(Node|array $node, string &$flat, array &$tails): bool
    {
        $image = $this->plannedImage($node);
        if ($image === null) {
            return false;
        }
        for ($at = strpos($image, '`'); $at !== false; $at = strpos($image, '`', $at + 1)) {
            $tails[strlen($flat) + $at] = true;
        }
        $flat .= $image;

        return true;
    }

    /**
     * The image's written backticks take part in the same lexical runs as neighboring text, but have no text owner.
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<mixed> $node
     */
    protected function plannedImage(Node|array $node): ?string
    {
        $alt = $this->read->alt($node) ?? '';
        $src = $this->read->string($node, 'src');
        if ($src === null || $this->read->has($node, 'key')) {
            return null;
        }

        return '![' . AltSource::image($alt, '()') . '](' . Inline::destination($src) . ')';
    }

    /**
     * The content of a span node in the leaf plan. C2-W-088: a code span of a link's text reads across the bracket
     * into the tail, whose backticks are written bare; a tail tick opens no span once the link forms, so it only closes.
     *
     * @param array<mixed> $node
     * @param array<mixed> $children
     * @param string $path
     * @param string $flat
     * @param array<int, array{string, int}> $owners
     * @param bool $atoms
     * @param array<int, true> $shielded
     * @param array<array{int, int}> $atomSpans
     * @param array<int, true> $tails
     */
    protected function planSpan(
        \MarkupCarve\Carve\Ast\Node|array $node,
        array $children,
        string $path,
        string &$flat,
        array &$owners,
        bool $atoms,
        array &$shielded,
        array &$atomSpans,
        array &$tails,
    ): bool {
        $link = $atoms ? $this->linkTail($node) : null;
        if ($link === null && Inline::holds($node, '`', 'children')) {
            return false;
        }
        $flat .= "\1";
        if (!$this->planNodes($children, $path . '/children', $flat, $owners, $atoms, $shielded, $atomSpans, $tails)) {
            return false;
        }
        $tail = "\1" . ($link === null ? '' : preg_replace('/[^`]+/', "\1", $link) . "\1");
        for ($at = strpos($tail, '`'); $at !== false; $at = strpos($tail, '`', $at + 1)) {
            $tails[strlen($flat) + $at] = true;
        }
        $flat .= $tail;

        return true;
    }

    /**
     * The destination and title of an inline link whose tail holds a backtick and whose other fields hold none.
     *
     * @param array<mixed> $node
     */
    protected function linkTail(\MarkupCarve\Carve\Ast\Node|array $node): ?string
    {
        $href = $this->read->string($node, 'href');
        $tooltip = $this->read->str($node, 'tooltip');
        if (
            $href === null || !str_contains($href . $tooltip, '`')
            || !$this->read->is($node, NodeType::Link)
        ) {
            return null;
        }

        $fields = $node instanceof \MarkupCarve\Carve\Ast\Node
            ? (new ReadonlyInput(kinds: true, nodeIds: false))->fields($node) : $node;

        return Inline::holds(array_diff_key($fields, ['children' => 0, 'href' => 0, 'tooltip' => 0]), '`')
            ? null : $href . ' ' . $tooltip;
    }

    /**
     * C2-W-092: a fence line takes the backslash before its first backtick.
     *
     * @param string $flat
     * @param array<int, array{string, int}> $owners
     *
     * @return array<int, true>
     */
    protected static function fenceLineTicks(string $flat, array $owners): array
    {
        $escaped = [];
        $start = 0;
        foreach (explode("\n", $flat) as $line) {
            $lead = strspn($line, " \t");
            if (($line[$lead] ?? '') === '`' && isset($owners[$start + $lead]) && LineShapes::isFenceLine($line, $lead, strlen($line))) {
                $escaped[$start + $lead] = true;
            }
            $start += strlen($line) + 1;
        }

        return $escaped;
    }

    /**
     * C2-I-015: whether the backtick runs of the bare `$flat` pair otherwise than the verbatim spellings at `$atomSpans`
     * stand. A run behind a backslash of text starts one tick later; a run in a literal attribute block opens nothing.
     *
     * @param string $flat
     * @param array<array{int, int}> $atomSpans
     * @param array<int, true> $shielded
     *
     * @return bool
     */
    protected static function barePairsOtherwise(string $flat, array $atomSpans, array $shielded): bool
    {
        $inAtom = static function (int $at) use ($atomSpans): bool {
            foreach ($atomSpans as [$from, $to]) {
                if ($at >= $from && $at < $to) {
                    return true;
                }
            }

            return false;
        };
        $runs = [];
        preg_match_all('/`+/', $flat, $matches, PREG_OFFSET_CAPTURE);
        foreach ($matches[0] as [$run, $at]) {
            if (isset($shielded[$at])) {
                continue;
            }
            $end = $at + strlen($run);
            $slashed = $at > 0 && $flat[$at - 1] === '\\' && !$inAtom($at) && !$inAtom($at - 1);
            $runs[] = [$slashed ? $at + 1 : $at, $end];
        }
        $held = [];
        foreach ($atomSpans as [$from, $to]) {
            $held[$from . ':' . $to] = true;
        }
        $count = count($runs);
        for ($open = 0; $open < $count; $open++) {
            [$start, $end] = $runs[$open];
            if ($start === $end) {
                continue;
            }
            for ($close = $open + 1; $close < $count; $close++) {
                if ($runs[$close][1] - $runs[$close][0] === $end - $start) {
                    if (!isset($held[$start . ':' . $runs[$close][1]])) {
                        return true;
                    }
                    $open = $close;

                    break;
                }
            }
        }

        return false;
    }

    /**
     * The spelling of a code span, math or literal node without attributes, whose ticks a leaf plan reads but does not
     * escape; null for another node.
     *
     * @param array<mixed> $node
     *
     * @return string|null
     */
    protected function plannedAtom(\MarkupCarve\Carve\Ast\Node|array $node): ?string
    {
        $type = $this->read->kind($node);
        if (!$type instanceof NodeType || !in_array($type, self::TICK_ATOMS, true) || $this->read->has($node, 'attrs')) {
            return null;
        }

        return $this->verbatimSpelling($node, $type);
    }
}
