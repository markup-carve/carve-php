<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\HardBreak;
use MarkupCarve\Carve\Ast\Node\Ruby;
use MarkupCarve\Carve\Ast\Node\SmallCaps;
use MarkupCarve\Carve\Ast\Node\SmartPunctuation;
use MarkupCarve\Carve\Ast\Node\Text as ReadonlyText;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Generated\WriterDelimiters as Marks;
use MarkupCarve\Carve\Generated\WriterInline as Atom;
use MarkupCarve\Carve\Generated\WriterPositions as Position;
use MarkupCarve\Carve\Inline\Chars;

/**
 * @internal
 */
trait InlineRules6
{
    /**
     * @var array<\MarkupCarve\Carve\Ast\NodeType>
     */
    private const KINDS_SOFT_BREAK_HARD_BREAK_AND_2 = [
        NodeType::SoftBreak,
        NodeType::HardBreak,
        NodeType::NonBreakingSpace,
        NodeType::Comment,
    ];

    /**
     * C2-I-025, C2-I-047: whether the text that a comment with a closer in its value leaves lets a bare mark open.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $children
     * @param string $mark
     */
    private function leftLetsOpen(array $children, string $mark): bool
    {
        $left = $this->leftOfComments($children, true);

        return $left === '' || (Chars::at($left, 0) !== ord($mark) && !Chars::isSpace(Chars::at($left, 0)));
    }

    /**
     * Whether the visible child beside a transparent comment allows the bare opener or closer.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $children
     * @param string $mark
     * @param bool $leading
     *
     * @return bool
     */
    private function commentFlankAllowsBare(array $children, string $mark, bool $leading): bool
    {
        $edge = $children[$leading ? 0 : count($children) - 1] ?? null;
        if (!$this->isBracedComment($edge)) {
            return true;
        }
        if ($this->leftOfComments($children, $leading) !== '') {
            return !$leading || $this->leftLetsOpen($children, $mark);
        }
        $visible = $this->visibleChildPastComments($children, $leading);
        if ($visible === null) {
            return true;
        }
        if ($this->read->isAny($visible, self::KINDS_SOFT_BREAK_HARD_BREAK_AND_2)) {
            return false;
        }
        if (!$visible instanceof ReadonlyText) {
            return true;
        }
        $value = $this->read->value($visible);
        if ($value === '') {
            return false;
        }
        $char = $leading ? Chars::at($value, 0) : Chars::before($value, strlen($value));
        if (!$leading) {
            return $char !== ord($mark) && !Chars::isSpace($char);
        }

        return $char !== ord($mark) && !Chars::isSpace($char) && !Chars::isGlue($char)
            && !str_starts_with($value, '\\ ');
    }

    /**
     * C2-W-069, C2-W-070: whether an emphasis or strong `$node` behind the character `$before` takes its braced form
     * whatever its texts are escaped to: beside a word character or its own mark, with content that starts or ends with
     * its mark, a space or a joining mark, or that holds its own kind or its mark where it pairs.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param int $before
     * @param int $after The character behind the node, or -1 where it is not known.
     * @param string|null $path The path of the node's children, to look up `$braced`; null where it is not known.
     * @param array<string, true> $braced The emphasis and strong nodes written braced.
     * @param bool $bareBreaks Whether a hard break is written as the bare line ending (C2-W-080).
     *
     * @return bool
     */
    public function bracedAlways(
        Node $node,
        int $before,
        int $after = -1,
        ?string $path = null,
        array $braced = [],
        bool $bareBreaks = false,
    ): bool {
        $type = Kinds::of($node);
        $mark = self::PAIRED[$type->value ?? ''] ?? null;
        $children = $this->read->childList($node);
        if ($type === null || $mark === null || $children === []) {
            return false;
        }
        $code = ord($mark);
        if ($before === $code || Chars::isWord($before) || $after === $code || Chars::isWord($after) || Chars::isGlue($after)) {
            return true;
        }
        $first = $children[0];
        $last = $children[count($children) - 1];
        $head = $first instanceof ReadonlyText ? $this->read->value($first) : '';
        $tail = $last instanceof ReadonlyText ? $this->read->value($last) : '';
        if ($head !== '') {
            $code = Chars::at($head, 0);
            if ($head[0] === $mark || Chars::isSpace($code) || Chars::isGlue($code)) {
                return true;
            }
        }
        $end = strlen($tail) - 1;
        $markEnd = $end >= 0 && $tail[$end] === $mark && ($end === 0 || $tail[$end - 1] !== Marks::LBRACE);
        if ($markEnd || ($end >= 0 && Chars::isSpace(Chars::before($tail, $end + 1)))) {
            return true;
        }
        // Without the paths of the spans written braced, only a mark that can pair counts (C2-I-053).
        $holds = $path === null
            ? $this->holdsMark($children, $mark, false, bareBreaks: $bareBreaks)
            : $this->holdsMark($children, $mark, true, $path, $braced, bareBreaks: $bareBreaks);

        return $holds || $this->holdsKind($children, $type);
    }

    /**
     * C2-I-055: whether the written content ends with a bare `{` and a mark, the mark of a braced opener, which is no
     * delimiter that pairs with the closer behind it.
     */
    private static function bracedOpenerEnd(string $inner): bool
    {
        $n = strlen($inner);
        if ($n < 2 || $inner[$n - 2] !== Marks::LBRACE) {
            return false;
        }
        $slashes = strspn(strrev(substr($inner, 0, $n - 2)), '\\');

        return $slashes % 2 === 0;
    }

    /**
     * Whether the run of `$run` marks at `$at` of the text `$nodes[$k]` is a brace's: the second mark of an empty pair
     * `{//}`, which takes its own closer and forms nothing beside any node (C2-I-043), or a bare brace's that no closer
     * takes (C2-I-055, C2-I-058). A node behind the text that spells no bare `$mark` keeps it, and its texts may hold
     * the closer.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param string|int $k
     * @param string $value
     * @param int $at
     * @param int $run
     * @param string $mark
     * @param string|false|null $later The open text of the nodes behind `$nodes[$k]`, read once per text; false until then.
     */
    private function braceKeepsMark(
        array $nodes,
        string|int $k,
        string $value,
        int $at,
        int $run,
        string $mark,
        string|false|null &$later,
    ): bool {
        if ($nodes === []) {
            return false;
        }
        if (
            $run === Position::EMPTY_PAIR_RUN && $at > 0 && $value[$at - 1] === Marks::LBRACE
            && ($value[$at + $run] ?? '') === Marks::RBRACE
        ) {
            return true;
        }
        if ($later === false) {
            $later = $k === array_key_last($nodes) ? '' : self::laterOpenText(array_slice($nodes, (int)$k + 1), $mark);
        }
        if ($later === null) {
            return false;
        }

        return $this->bareBraceTakes($value, $at, $run, $mark, $later);
    }

    /**
     * Whether the run of `$run` marks at `$at` belongs to a bare brace before it that no later closer gives a backslash:
     * one mark is that opener's (C2-I-060), and in `{**}` the second closes it holding nothing (C2-I-043).
     */
    private function bareBraceTakes(string $value, int $at, int $run, string $mark, string $later): bool
    {
        if (
            $at === 0 || $value[$at - 1] !== Marks::LBRACE || $run > Position::EMPTY_PAIR_RUN
            || ($run === Position::EMPTY_PAIR_RUN && ($value[$at + $run] ?? '') !== Marks::RBRACE)
        ) {
            return false;
        }

        // No pair of the scan spans the end of `$value`, so the later texts are read from their own start.
        return !$this->w->text->bracedCloserFrom($value, $at + $run, $mark)
            && ($later === '' || !$this->w->text->bracedCloserFrom($later, 0, $mark));
    }

    /**
     * C2-W-070: the content holds its own kind.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param \MarkupCarve\Carve\Ast\NodeType $type
     *
     * @return bool
     */
    private function holdsKind(array $nodes, NodeType $type): bool
    {
        foreach ($nodes as $node) {
            $kinds = $this->read->suppliedKinds($node);
            $holds = $kinds === null ? $this->holdsKind($this->read->childList($node), $type) : in_array($type->value, $kinds, true);
            if ($this->read->is($node, $type) || $holds) {
                return true;
            }
        }

        return false;
    }

    /**
     * C2-W-070: the content holds its own delimiter where it can open, close or stand between two word characters.
     * A bracket bounds the delimiter stack, so the text inside one does not count, and a mark between two word
     * characters inside a braced span is text for the pair around it (C2-I-053). A mark between two spaces and a run of
     * two (C2-I-049) are text, unless a brace beside the run takes an escape that leaves one mark alone.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param string $mark
     * @param bool $words Whether a mark between two word characters counts.
     * @param string $path The path of `$nodes`, to look up `$braced`.
     * @param array<string, true> $braced The emphasis and strong nodes written braced: a braced closer drops the marks
     *   between word characters its span held (C2-I-053).
     * @param bool $nested Whether `$nodes` is the content of a span inside the content tested. Its closer drops the
     *   openers opened in it (C2-I-047), so there only a mark that can close counts.
     * @param bool $bareBreaks Whether a hard break is written as the bare line ending (C2-W-080).
     * @param int $edge The delimiter of the pair whose content `$nodes` is, read beside a mark at its edges.
     *
     * @return bool
     */
    public function holdsMark(
        array $nodes,
        string $mark,
        bool $words = true,
        string $path = '',
        array $braced = [],
        bool $nested = false,
        bool $bareBreaks = false,
        int $edge = 0x20,
    ): bool {
        $first = array_key_first($nodes);
        $last = array_key_last($nodes);
        $siblingsHold = $this->textsHold($nodes, $mark);
        foreach ($nodes as $k => $node) {
            $type = Kinds::of($node);
            if ($type === NodeType::Text) {
                $value = $this->read->value($node);
                $n = strlen($value);
                $later = false;
                for ($at = strpos($value, $mark); $at !== false; $at = strpos($value, $mark, $at + 1)) {
                    $run = strspn($value, $mark, $at);
                    if ($run > 1 && ($at === 0 || $value[$at - 1] !== Marks::LBRACE)) {
                        $at += $run - 1;

                        continue;
                    }
                    if ($this->braceKeepsMark($nodes, $k, $value, $at, $run, $mark, $later)) {
                        $at += $run - 1;

                        continue;
                    }
                    $before = $at > 0 ? Chars::before($value, $at) : self::edgeBefore($k === $first, $edge);
                    $after = $at + 1 < $n ? Chars::at($value, $at + 1) : $this->edgeAfter($nodes, $k, $k === $last, $edge, $bareBreaks);
                    if (self::markCounts($before, $after, $words, $nested)) {
                        return true;
                    }
                }
            } elseif ($this->tailHoldsMark($node, $mark, $words)) {
                return true;
            } elseif (!in_array($type, self::BARRIERS, true) && $this->read->children($node) !== null) {
                $at = $path . '/' . $k . '/children';
                $wordsInside = $words && !isset(self::BRACED[$type->value ?? '']) && !isset($braced[$path . '/' . $k]);
                $inner = self::nestedEdge($siblingsHold, $type);
                if ($this->holdsMark($this->read->childList($node), $mark, $wordsInside, $at, $braced, true, $bareBreaks, $inner)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether a mark between `$before` and `$after` can pair, for `holdsMark()`.
     */
    private static function markCounts(int $before, int $after, bool $words, bool $nested): bool
    {
        // C2-I-047, C2-I-050: behind a word character the mark cannot open, and a joining mark after it keeps it from
        // closing.
        if (Chars::isWord($before) && Chars::isGlue($after)) {
            return false;
        }
        if (Chars::isWord($before) && Chars::isWord($after)) {
            return $words;
        }

        return !(Chars::isSpace($before) && Chars::isSpace($after))
            && (!$nested || Marks::canClose($before, $after));
    }

    /**
     * The delimiter a mark at the edges of a nested node of `$type` stands beside. Where a sibling text holds the mark,
     * the C2-W-088 round for that kind escapes every potential opener of it in the block, the one at the edge too, so
     * the edges read as before.
     *
     * @param bool $siblingsHold
     * @param \MarkupCarve\Carve\Ast\NodeType|null $type
     *
     * @return int
     */
    private static function nestedEdge(bool $siblingsHold, ?NodeType $type): int
    {
        return $siblingsHold ? 0x20 : self::pairEdge($type);
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param string $mark
     *
     * @return bool
     */
    private function textsHold(array $nodes, string $mark): bool
    {
        foreach ($nodes as $node) {
            if ($node instanceof ReadonlyText && str_contains($this->read->value($node), $mark)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The delimiter beside the edges of the content of a node of `$type`, a space for a node that is no pair.
     */
    private static function pairEdge(?NodeType $type): int
    {
        $name = $type->value ?? '';

        return isset(self::PAIRED[$name]) ? ord(self::PAIRED[$name]) : 0x20;
    }

    /**
     * At the start of a pair's content a mark stands next to that pair's own delimiter.
     */
    private static function edgeBefore(bool $first, int $edge): int
    {
        return $first ? $edge : 0x20;
    }

    /**
     * At the end of a pair's content a mark stands next to that pair's own delimiter, elsewhere what `breakAfter` reads.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param string|int $k
     * @param bool $last
     * @param int $edge
     * @param bool $bareBreaks
     *
     * @return int
     */
    private function edgeAfter(array $nodes, string|int $k, bool $last, int $edge, bool $bareBreaks): int
    {
        return $last && $edge !== 0x20 ? $edge : $this->breakAfter($nodes, $k, $bareBreaks);
    }

    /**
     * What the text `$nodes[$k]` reads at its end: the backslash of a hard break behind it, which is no whitespace and
     * lets a mark before it open (C2-I-047), else a line edge. Written as the bare line ending (C2-W-080), a hard
     * break is a line edge too.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param string|int $k
     * @param bool $bareBreaks
     *
     * @return int
     */
    private function breakAfter(array $nodes, string|int $k, bool $bareBreaks): int
    {
        $next = !$bareBreaks && is_int($k) ? $nodes[$k + 1] ?? null : null;

        // A smart punctuation node writes its source character directly beside the preceding text. Treat that
        // character as the flank of a trailing pair mark when choosing the form before the repair rounds.
        $source = ($next instanceof Node) && $next instanceof SmartPunctuation
            ? $this->read->source($next) : null;
        if ($source !== null) {
            return Chars::at($source, 0);
        }

        return ($next instanceof Node) && $next instanceof HardBreak ? Atom::ESCAPE_CODE : 0x20;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $mark
     * @param string $path
     * @param \MarkupCarve\Carve\Writer\Context $c
     *
     * @return string
     */
    private function braced(Node $node, string $mark, string $path, Context $c): string
    {
        $children = $this->read->childList($node);
        if ($this->read->holdNothing($children)) {
            $this->w->lose($path, Kinds::name($node), null);
            (new HeldExtensions($this->read))->lose($this->w, $node, $path);

            return '';
        }
        $c->last = ord($mark);
        $c->lineStart = false;
        $marks = $c->marks;
        $c->marks .= $mark;
        $spanTexts = $c->spanTexts;
        // Only the escape decisions read the facts, and a traced write spells its texts bare.
        if ($c->writerState?->repairTrace === null) {
            $this->noteSpanTexts($children, $path . '/children', $mark, $c);
        }
        $inner = $this->enclosed($children, $path . '/children', $c, ord($mark));
        $c->spanTexts = $spanTexts;
        $c->marks = $marks;

        return Marks::LBRACE . $mark . $inner . $mark . Marks::RBRACE;
    }

    /**
     * Content between brackets, as a span, an inline footnote or an extension label (C2-W-116).
     *
     * @param string $open
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     * @param \MarkupCarve\Carve\Writer\Context $c
     * @param bool $caretCase Whether a leading text caret takes C2-W-125 case five: span text, not an extension label,
     *     which forms with the caret bare.
     *
     * @return string
     */
    private function bracketed(string $open, Node $node, string $path, Context $c, bool $caretCase = true): string
    {
        $children = $this->read->childList($node);
        $afterBang = $this->spanAfterBang;
        $note = $open === Atom::NOTE;
        $this->noteDepth += $note ? 1 : 0;
        try {
            $inner = $this->inside($children, $path . '/children', $c, !$note);
        } finally {
            $this->noteDepth -= $note ? 1 : 0;
        }
        // C2-W-125 case five: a caret at the start of span text would read as a footnote reference, except behind a
        // bare `!` and inside an inline footnote.
        if (
            $caretCase && !$note && !$afterBang && $this->noteDepth === 0 && !isset($this->w->caseEightLinks[$path])
            && $this->leadsWithCaretText($children)
            && ($this->w->repairTrace?->startsWithCaret($inner) ?? str_starts_with($inner, Atom::CARET))
        ) {
            $inner = '\\' . $inner;
        }

        return $open . $inner . ']';
    }

    /**
     * Whether a span whose text starts with a caret follows a bare `!` in `$out`.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $out
     *
     * @return bool
     */
    private function followsBareBang(Node $node, string $out): bool
    {
        if (!str_ends_with($out, Atom::IMAGE) || !$this->leadsWithCaretText($this->read->childList($node))) {
            return false;
        }
        $out = $this->w->repairTrace?->source($out) ?? $out;
        $at = strlen($out) - 1;
        $slashes = 0;
        while ($at - $slashes - 1 >= 0 && $out[$at - $slashes - 1] === Atom::ESCAPE) {
            $slashes++;
        }

        return $slashes % 2 === 0;
    }

    /**
     * C2-W-125 case five escapes the caret of text only: an inline footnote that starts the content stays one. A ruby
     * and small caps have no mark of their own, so the text in them can start the content (C2-A-175).
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $children
     *
     * @return bool
     */
    private function leadsWithCaretText(array $children): bool
    {
        while ($children !== []) {
            $first = array_shift($children);
            if ($first instanceof ReadonlyText) {
                $value = $this->read->str($first, 'value');
                if ($value !== '') {
                    return str_starts_with($value, Atom::CARET);
                }
            } elseif ($first instanceof SmallCaps) {
                $children = [...$this->read->childList($first), ...$children];
            } else {
                $pair = $first instanceof Ruby ? $first->pairs[0] ?? null : null;
                $children = $pair === null ? [] : $this->read->nodes($pair, 'base') ?? [];
            }
        }

        return false;
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $children
     * @param string $path
     * @param \MarkupCarve\Carve\Writer\Context $c
     * @param bool $notes Whether a footnote can form in the content: not inside an inline footnote.
     *
     * @return string
     */
    private function inside(array $children, string $path, Context $c, bool $notes = true): string
    {
        // The copy must not share the leaf's run log: the content below appends to it, and a shared log is copied in
        // full on each append, once per bracketed node of the leaf.
        // A code span reads over the bracket, so the backtick plan of the leaf around it stays (C2-W-088).
        if ($c->flat !== null && $c->leafNodes !== null) {
            $this->w->text->hasTickPlan($c);
        }
        $log = $c->runLog;
        $c->runLog = [];
        $outer = clone $c;
        $c->runLog = $log;
        unset($log);
        $bracket = $c->inBracket;
        $marks = $c->marks;
        $pairs = $c->bracketPairs;
        $c->inBracket = true;
        // C2-I-089: inside an inline footnote, at any depth, `[^` and `^[` are ordinary brackets.
        // C2-I-064: a brace behind a pair opens no attribute block where no `}` stands anywhere in the leaf. A nested
        // bracket reads the answer of its top-level leaf, which is found once per leaf.
        $braces = $bracket ? $c->leafBraces ?? true : $c->leafBraces ??= $c->leafNodes === null || $this->mayWriteBrace($c->leafNodes);
        $capped = false;
        $c->bracketPairs = $this->pairedBrackets($children, $path, $c->labels, $notes && $this->noteDepth === 0, $braces, $capped);
        $pastCap = $c->pastCap;
        $c->pastCap = $pastCap || $capped;
        // A bracket is a barrier of the delimiter stack: no closer inside it reaches a node outside.
        $c->marks = '';
        $c->last = Atom::OPEN_CODE;
        $c->lineStart = false;
        // A bracketed list is its own escape leaf. Its text offsets cannot use the surrounding list's flattened text.
        $c->flat = null;
        $c->flatAt = [];
        $c->flatTypes = [];
        $c->flatFirst = [];
        $c->flatAtoms = [];
        $c->flatBraces = [];
        $c->flatNodes = [];
        $c->closers = null;
        $c->partners = null;
        $inner = $this->enclosed($children, $path, $c, Atom::CLOSE_CODE);
        $c->flat = $outer->flat;
        $c->flatAt = $outer->flatAt;
        $c->flatTypes = $outer->flatTypes;
        $c->flatFirst = $outer->flatFirst;
        $c->flatAtoms = $outer->flatAtoms;
        $c->flatBraces = $outer->flatBraces;
        $c->flatNodes = $outer->flatNodes;
        $c->closers = $outer->closers;
        $c->partners = $outer->partners;
        $c->leafNodes = $outer->leafNodes;
        $c->leafPath = $outer->leafPath;
        $c->tickPlan = $outer->tickPlan;
        $c->tickAt = $outer->tickAt;
        $c->tickForced = $outer->tickForced;
        $c->inBracket = $bracket;
        $c->bracketPairs = $pairs;
        $c->pastCap = $pastCap;
        $c->marks = $marks;

        return $inner;
    }

    /**
     * The content of a pair or a bracket.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param string $path
     * @param \MarkupCarve\Carve\Writer\Context $c
     * @param int $next
     */
    private function enclosed(array $nodes, string $path, Context $c, int $next): string
    {
        $held = $c->heldBreaks;
        $c->heldBreaks = $c->inCell;
        $out = $this->content($nodes, $path, $c, $next);
        $c->heldBreaks = $held;

        return $out;
    }
}
