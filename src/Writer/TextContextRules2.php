<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Code;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\AttributeParser;
use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Generated\WriterBlocks as Shape;
use MarkupCarve\Carve\Generated\WriterDelimiters as Marks;
use MarkupCarve\Carve\Generated\WriterInline as Atom;
use MarkupCarve\Carve\Generated\WriterPositions as Position;
use MarkupCarve\Carve\Inline\Chars;
use MarkupCarve\Carve\Snippet\Syntax;

/**
 * @phpstan-import-type WriteState from \MarkupCarve\Carve\Writer\Text
 * @internal
 */
trait TextContextRules2
{
    /**
     * @var array<\MarkupCarve\Carve\Ast\NodeType>
     */
    private const KINDS_LINK_IMAGE_AND_3 = [
        NodeType::Link,
        NodeType::Image,
        NodeType::Span,
        NodeType::InlineFootnote,
        NodeType::InlineExtension,
    ];

    /**
     * @param string $value
     * @param int $i
     * @param int $prev
     * @param int $after
     * @param \MarkupCarve\Carve\Writer\Context $c
     * @param int $next
     *
     * @return bool
     */
    private function needs(string $value, int $i, int $prev, int $after, Context $c, int $next): bool
    {
        $ch = $value[$i];
        if (str_contains(self::ALWAYS, $ch)) {
            return true;
        }
        // C2-I-055, C2-I-060: a mark before `}` closes the node of that mark open around the text, so the mark takes the
        // backslash; with none open the closer is text.
        if (Text::closesOpenMark($ch, $after, $c)) {
            return !Text::emptyBracedCloser($value, $i, $c) && !Text::bracedOpenerMark($value, $i, $c);
        }

        // C2-W-090: a sigil glued to the bracket or the backtick of a node may form a construct with it, as `![` an
        // image; whether it does depends on that node, so the read-back decides.
        if ($i === strlen($value) - 1 && Text::gluedSigil($ch, $next)) {
            return !$this->bareSigils && $this->undecided();
        }

        if (isset(Tables::BARE_DELIMITERS[$ch])) {
            return $this->pairs($value, $i, $prev, $after, $c);
        }

        return match ($ch) {
            Atom::OPEN => $this->bracket($value, $i, $c),
            Marks::LBRACE => $this->braceOrUse($value, $i, $c, $after, $this->markEscaped($value, $i, $c, $next)),
            // C2-W-097: a backslash before ASCII punctuation, a space or a line end.
            Atom::ESCAPE => RepairTrace::doubled($value, $i, $next, $c->inCell),
            Atom::CLOSE => $c->inBracket,
            // C2-W-098
            Shape::PIPE => $c->inCell,
            Marks::RBRACE => false,
            Atom::HYPHEN => $this->hyphen($value, $i, $c, $next),
            Atom::DOT => $this->dot($value, $i, $c),
            default => $this->sigil($value, $i, $prev, $after, $next, $c),
        };
    }

    /**
     * C2-W-094: an opening bracket of the leaf's own text forms a construct when its pair is followed by a link tail, a
     * label, `[]` or a brace block, when it follows `^` or starts `[^`, or when its label resolves as a reference. A
     * bracket inside another node is planned on its own text: one that forms a construct there takes the backslash,
     * and the read-back decides the others.
     *
     * @param string $value
     * @param int $i
     * @param \MarkupCarve\Carve\Writer\Context $c
     *
     * @return bool
     */
    private function bracket(string $value, int $i, Context $c): bool
    {
        if ($c->inBracket) {
            return true;
        }
        if ($c->here < 0) {
            // C2-I-118: near the depth cap the leaf keeps the backslash of every nested bracket.
            $flat = (string)$c->flat;
            if ($this->nestedCap === null || $this->nestedCap[0] !== $flat) {
                $this->nestedCap = [$flat, Text::openDepth($flat) >= Tables::INLINE_DEPTH];
            }
            $this->depthCapSeen = $this->depthCapSeen || $this->nestedCap[1];
            if ($this->conservative || $this->nestedCap[1]) {
                return true;
            }
            if ($this->nestedBrackets === null || $this->nestedBrackets[0] !== $value || $this->nestedBrackets[1] !== $c->labels) {
                $this->nestedBrackets = [$value, $c->labels, $this->bracketPlan($value, $c->labels, [], [])];
            }

            return ($this->nestedBrackets[2][$i] ?? true) || $this->undecided();
        }
        $c->brackets ??= $this->brackets((string)$c->flat, $c->labels, $c->flatFirst, $this->sealed($c), $this->caseFiveLinks($c));

        return $c->brackets[$c->here + $i] ?? true;
    }

    /**
     * The decision for every opening bracket of the leaf, from right to left: a bracket that takes a backslash pairs
     * with nothing, so its closing bracket stays open for the brackets before it. A pair across another node is not
     * known and takes the backslash.
     *
     * @param string $flat
     * @param array<string, true> $labels
     * @param array<int, int> $nodeFirst
     * @param array<int, true> $sealed
     * @param array<int, true> $caseFive
     *
     * @return array<int, bool>
     */
    private function brackets(string $flat, array $labels, array $nodeFirst, array $sealed, array $caseFive): array
    {
        // C2-I-118: near the depth cap a bracket that pairs nothing still counts, so the plan keeps its backslash
        // there rather than leave the bracket to the read-back.
        $conservative = $this->conservative;
        $this->conservative = $conservative || Text::openDepth($flat) >= Tables::INLINE_DEPTH;
        try {
            return $this->bracketPlan($flat, $labels, $nodeFirst, $sealed, $caseFive);
        } finally {
            $this->conservative = $conservative;
        }
    }

    /**
     * @param string $flat
     * @param array<string, true> $labels
     * @param array<int, int> $nodeFirst
     * @param array<int, true> $sealed
     * @param array<int, true> $caseFive The inline links `caseFiveLinks()` finds, by offset.
     *
     * @return array<int, bool>
     */
    private function bracketPlan(string $flat, array $labels, array $nodeFirst, array $sealed, array $caseFive = []): array
    {
        $out = [];
        $open = [];
        $labelSizes = [];
        foreach ($labels as $label => $_) {
            $labelSizes[strlen((string)$label)] = true;
        }
        // A folded key has the non-whitespace bytes and one byte per internal whitespace run. Keep the two counts
        // at each closer so a nested candidate need not copy and fold every enclosing substring.
        $closerCounts = [];
        $nonspace = 0;
        $spaceRuns = 0;
        $nextIsSpace = false;
        $node = PHP_INT_MAX;
        $holder = PHP_INT_MAX;
        $first = PHP_INT_MAX;
        // Whether no `]` stands between the bracket and the nearest node behind it.
        $bareToNode = false;
        for ($k = strlen($flat) - 1; $k >= 0; $k--) {
            $ch = $flat[$k];
            if ($ch === "\0") {
                $node = $k;
                $bareToNode = true;
                $holder = Text::holderAt($sealed, $k, $holder);
            } elseif ($ch === Atom::CLOSE) {
                $open[] = $k;
                $first = $k;
                $bareToNode = false;
                Text::recordCloser($closerCounts, $labelSizes, $k, $nonspace, $spaceRuns);
            } elseif ($ch === Atom::OPEN && Text::caseFiveOpener($flat, $k, $open, $bareToNode, $node, $caseFive, $labels)) {
                $out[$k] = true;
                $this->caseFive = true;
            } elseif ($ch === Atom::OPEN) {
                // C2-I-076: a footnote label ends at the first closing bracket.
                $pair = $open === [] ? PHP_INT_MAX : $open[count($open) - 1];
                // C2-I-087: a caret of the text, or the caret an inline footnote glued behind starts with.
                $caret = ($flat[$k + 1] ?? '') === Atom::CARET || (($flat[$k + 1] ?? '') === "\0"
                    && ($nodeFirst[$k + 1] ?? -1) === Atom::CARET_CODE);
                $close = $caret ? $first : $pair;
                // A footnote label ends at the first `]` written, a node's own closing bracket too.
                $size = Text::foldedSize($flat, $k, $close, $nonspace, $spaceRuns, $closerCounts);
                $out[$k] = $this->forms(
                    $flat,
                    $k,
                    $close,
                    $close === PHP_INT_MAX && !$caret ? $holder : $node,
                    $labels,
                    $labelSizes,
                    $size,
                    $nodeFirst,
                );
                if (!$out[$k]) {
                    array_pop($open);
                }
            }
            if ($labelSizes !== []) {
                Text::countFoldedByte($ch, $nonspace, $spaceRuns, $nextIsSpace);
            }
        }

        return $out;
    }

    /**
     * @param string $flat
     * @param int $at
     * @param int $close
     * @param int $node
     * @param array<string, true> $labels
     * @param array<int, true> $labelSizes
     * @param int $size Folded byte length of the candidate, or -1 without a closer.
     * @param array<int, int> $nodeFirst
     *
     * @return bool
     */
    private function forms(
        string $flat,
        int $at,
        int $close,
        int $node,
        array $labels,
        array $labelSizes,
        int $size,
        array $nodeFirst,
    ): bool {
        if ($close === PHP_INT_MAX) {
            // The written form of a node behind the bracket may hold its pair.
            return $node !== PHP_INT_MAX && $this->undecided();
        }
        $tail = $flat[$close + 1] ?? '';
        if ($node < $close || ($tail !== '' && str_contains("([{\0", $tail))) {
            return $this->undecided();
        }
        if (($flat[$at + 1] ?? '') === Atom::CARET || ($at > 0 && $flat[$at - 1] === Atom::CARET)) {
            return $this->undecided();
        }

        return isset($labelSizes[$size]) && isset($labels[Chars::fold(substr($flat, $at + 1, $close - $at - 1))]);
    }

    /**
     * C2-W-088: a bracket the plan cannot decide is written bare, and the read-back reports it where the bare parse
     * forms a construct the tree lacks.
     */
    private function undecided(): bool
    {
        if ($this->conservative) {
            return true;
        }
        $this->undecided = true;

        return false;
    }

    /**
     * C2-I-128: text that reads as a snippet use takes the backslash on its first `{`; any other brace is `brace()`'s.
     */
    private function braceOrUse(string $value, int $i, Context $c, int $after, bool $markEscaped): bool
    {
        return ($after === Marks::LBRACE_CODE && Syntax::useEnd($value, $i, strlen($value)) > 0)
            || $this->brace($value, $i, $c, $after, $markEscaped);
    }

    /**
     * carve-js places no such backslash while it writes; the rounds of a group write decide it.
     */
    private function braceOutsideFlat(string $value, int $i, Context $c): bool
    {
        if ($this->group->active()) {
            $this->group->diverge();

            return false;
        }

        return $this->braceInSpan($value, $i, $c);
    }

    private function brace(string $value, int $i, Context $c, int $after, bool $markEscaped): bool
    {
        $flat = (string)$c->flat;
        $at = $c->here + $i;
        if ($c->here < 0) {
            return $this->braceOutsideFlat($value, $i, $c);
        }
        if (($flat[$at] ?? '') !== Marks::LBRACE) {
            return true;
        }
        $hostBlock = $this->hostBlockBrace($flat, $at, $c);
        if ($hostBlock !== null) {
            return $hostBlock;
        }
        if ($this->braceTakesNode($flat, $at, $c)) {
            return true;
        }
        $mark = $flat[$at + 1] ?? '';
        // C2-W-125 case one: a brace glued before a node reads on into the first character of the node.
        if ($mark === "\0") {
            $mark = $after >= 0 && $after < 0x80 ? chr($after) : '';
            // C2-I-060: a braced opener with no closer still takes the mark of the node, which then cannot open.
            if (!isset($c->flatAtoms[$at + 1]) && $mark !== '' && str_contains(self::MARKS, $mark)) {
                $c->gluedBrace = true;
                $c->gluedNode = $mark !== Marks::EDITORIAL;

                return true;
            }
        } elseif ($markEscaped) {
            return false;
        }
        if ($mark === '' || !str_contains(self::MARKS, $mark)) {
            return false;
        }

        return $this->closerFollows($flat, $at + 1, $mark, $c)
            || $this->commentCloses($value, $i, $c);
    }

    /**
     * C2-I-036: a valid attribute block glued to the end of a host attaches to it; behind another node, as a
     * non-breaking space, the read-back decides. Null where the brace at `$at` starts no such block.
     */
    private function hostBlockBrace(string $flat, int $at, Context $c): ?bool
    {
        $host = $c->flatTypes[$at - 1]->value ?? '';
        if ($at === 0 || $flat[$at - 1] !== "\0" || isset(self::NO_HOSTS[$host])) {
            return null;
        }
        if ($host !== NodeType::Code->value || !$this->isRawSuffix($flat, $at)) {
            $spelled = $this->spelledFrom($c, $at);
            if (AttributeParser::readRun($spelled, 0, strlen($spelled), new Attrs()) < 0) {
                return null;
            }
        }
        if (!isset(self::HOSTS[$host])) {
            return $this->undecided();
        }
        // C2-W-125 case six: the block would lengthen the host, so its backslash gives no kind (C2-W-088).
        $c->gluedBrace = true;
        $c->gluedNode = false;

        return true;
    }

    /**
     * C2-I-021: whether `{=name}` stands at `$at`, which turns the code span before it into raw content.
     */
    private function isRawSuffix(string $flat, int $at): bool
    {
        if (substr_compare($flat, Position::RAW_SUFFIX, $at, 2) !== 0 || strspn($flat, Tables::RAW_NAME_FIRST, $at + 2, 1) === 0) {
            return false;
        }

        return ($flat[$at + 3 + strspn($flat, Tables::RAW_NAME_REST, $at + 3)] ?? '') === Marks::RBRACE;
    }

    /**
     * @param string $value
     * @param array{string, bool, bool, bool, int, array<int, \MarkupCarve\Carve\Ast\Node>, int} $span
     */
    private function isRawBehindCode(string $value, array $span): bool
    {
        // Behind the last text, the closer of a deleted span ends the name: `{=html-}`.
        $source = $span[1] ? $value : $value . $span[0] . Marks::RBRACE;

        return ($span[5][$span[6] - 2] ?? null) instanceof Code && $this->isRawSuffix($source, 0);
    }

    /**
     * C2-W-088: a `{` in the text of a span is bare only where it opens nothing: no mark, brace or quote behind it, no
     * node before it to take an attribute block (C2-I-036), and no `}` or node behind it in the span, so that the rest
     * of the text with the span's closer reads as no attribute block either.
     *
     * @param string $value
     * @param int $i
     * @param \MarkupCarve\Carve\Writer\Context $c
     *
     * @return bool
     */
    private function braceInSpan(string $value, int $i, Context $c): bool
    {
        $span = $c->spanTexts[$c->textPath] ?? null;
        if ($span === null) {
            return true;
        }
        $next = $value[$i + 1] ?? '';
        $rest = substr($value, $i);
        if (Text::emptyPairAt($rest, $i === 0 && $span[2])) {
            return false;
        }
        // A node behind the text may supply the closer, or keep the brace from forming; the read-back decides.
        $later = Text::laterSpanText($span, $next);
        // C2-I-036: behind a node a brace may open its attribute block; a bare `/` or `*` opener behind may close.
        if (
            $i === 0 && $span[2]
            && ($this->isRawBehindCode($value, $span) || $this->escapedBehindNode($next, $later, array_slice($span[5], $span[6], 1)))
        ) {
            return true;
        }
        // A later node of the brace's mark takes the closer it spells; the span's own closer of that mark stays free.
        if ($later === null) {
            return ($next === $span[0] && $i < strlen($value) - 1)
                || $this->braceBeforeNode($value, $i, $span, $c);
        }
        $probe = $rest . $span[0] . Marks::RBRACE;
        // C2-I-043: a braced opener needs its closer behind at least one character, a comment none. A brace before `/`
        // or `*` takes the mark from the bare pairs (C2-I-060), so the pairing escapes decide those.
        $marks = Marks::BRACED_ONLY_MARKS . Marks::COMMENTS;
        // C2-I-057, C2-W-125 case one: glued before the span's own closer, the opener takes that closer and holds
        // nothing, so the span does not form.
        if (Text::gluedBeforeOwnCloser($value, $i, $span, $later)) {
            // C2-W-088: a backslash of C2-W-125 gives no kind.
            $c->gluedBrace = true;
            $c->gluedNode = false;

            return true;
        }
        $from = $next === Marks::COMMENT ? 2 : 3;
        if ($next !== '' && str_contains($marks, $next) && !str_contains(substr($probe, $from), $next . Marks::RBRACE)) {
            return $this->commentCloses($value, $i, $c);
        }
        // C2-I-036: a whole attribute block of the text behind no node is literal, an empty one too.
        if (Text::literalBlockEnd($value, $i, true) > $i) {
            return false;
        }
        // A brace before another brace opens nothing itself; the later brace decides.
        if ($next === Marks::LBRACE) {
            return false;
        }
        // C2-I-043, C2-I-051, C2-I-060: a bare brace before `/` or `*` with no closer of that mark behind at least one
        // character in the span opens nothing: the span's closer drops it, so C2-W-088 places no backslash there.
        $closerProbe = $rest . $later . ($span[3] || $span[4] === Marks::RBRACE_CODE ? $span[0] . Marks::RBRACE : $span[0]);
        if (isset(Tables::BARE_DELIMITERS[$next]) && Text::lastCloser($closerProbe, $next) < 3) {
            return false;
        }
        if ($next === '' || str_contains(self::MARKS . Marks::LBRACE . Marks::RBRACE, $next)) {
            return true;
        }

        return Text::blockTakesSpanCloser($probe, $c);
    }

    /**
     * Whether a brace in front of a node of its span takes a backslash. The read-back decides any but a comment that closes.
     *
     * @param string $value
     * @param int $i
     * @param array{string, bool, bool, bool, int, array<int, \MarkupCarve\Carve\Ast\Node>, int} $span
     * @param \MarkupCarve\Carve\Writer\Context $c
     */
    private function braceBeforeNode(string $value, int $i, array $span, Context $c): bool
    {
        if (($value[$i + 1] ?? '') !== Marks::COMMENT) {
            return $this->undecided();
        }
        $c->commentClosers ??= new CommentClosers();
        $leaf = $c->leafContent === null ? null : $c->commentClosers->leaf(...$c->leafContent);
        $at = $c->fragmentFrom + $i;
        $bare = $leaf !== null && $leaf->isBareNearer($at, $c->textPath);
        $closes = $c->commentClosers->follow($value, $i, $c->textPath, $span[5], $span[6]);
        if ($bare && !$leaf->takesNode($at, $c->textPath)) {
            // Only an undecided brace may send the whole document through the repairs.
            $this->undecided = $this->undecided || !$closes;

            return false;
        }

        return $closes
            || (!$bare && $leaf !== null && $leaf->closes($value, $i, $c->textPath, $c->fragmentFrom))
            || $this->undecided();
    }

    /**
     * C2-I-043: whether a `{%` stands at `$i` that a closer behind its mark or brackets would end. The body of a comment is
     * raw, so it runs over their closers.
     */
    private function commentCloses(string $value, int $i, Context $c): bool
    {
        if ($c->leafContent === null || ($value[$i + 1] ?? '') !== Marks::COMMENT) {
            return false;
        }
        $c->commentClosers ??= new CommentClosers();
        $leaf = $c->commentClosers->leaf(...$c->leafContent);

        return $leaf->closes($value, $i, $c->textPath, $c->fragmentFrom) && !$leaf->isBareNearer($c->fragmentFrom + $i, $c->textPath);
    }

    /**
     * C2-I-043, C2-I-060: whether the closer of the mark at `$from` can follow it in the written leaf.
     *
     * @param string $flat
     * @param int $from
     * @param string $mark
     * @param \MarkupCarve\Carve\Writer\Context $c
     *
     * @return bool
     */
    private function closerFollows(string $flat, int $from, string $mark, Context $c): bool
    {
        $c->closers ??= $this->closers($flat, $c);
        [$offsets, $shifts, $closes, $forced, $opened, $written] = $c->closers;
        if (($forced[$mark] ?? -1) > $from) {
            return true;
        }
        // A closer spelled by the opening mark of a later span stands only in its bare spelling: the read-back decides.
        if (($opened[$mark] ?? -1) > $from) {
            return $this->undecided();
        }
        // The run starts behind the mark, which is the first character of an atom at `$from`.
        $start = Text::writtenAt($from, $offsets, $shifts) + 1;
        // C2-I-043, C2-I-057: a closer glued behind the opener takes it holding nothing, so `{^^}` forms nothing.
        if ($mark !== Marks::COMMENT && substr($written, $start, 2) === $mark . Marks::RBRACE) {
            return false;
        }
        // C2-I-043: a braced pair other than a comment holds at least one character, so `{==}` forms nothing.
        $last = $closes[$mark] ?? -1;

        return $last >= $start + ($mark === Marks::COMMENT ? 0 : 1);
    }

    /**
     * Whether the mark behind the brace at `$i` takes a backslash of its own, so that the brace opens nothing.
     *
     * @param string $value
     * @param int $i
     * @param \MarkupCarve\Carve\Writer\Context $c
     * @param int $next
     *
     * @return bool
     */
    private function markEscaped(string $value, int $i, Context $c, int $next): bool
    {
        $j = $i + 1;
        // A mark at the end of the text is escaped for what follows it, which a later parse may read differently.
        if ($j >= strlen($value) - 1 || !str_contains(self::MARKS, $value[$j])) {
            return false;
        }
        $after = $j + 1 < strlen($value) ? Chars::at($value, $j + 1) : $next;
        // The mark is tested as it stands behind a bare brace.
        $c->escapedAt[$i] = false;
        $escaped = $this->needs($value, $j, Marks::LBRACE_CODE, $after, $c, $next);
        unset($c->escapedAt[$i]);

        return $escaped;
    }

    /**
     * C2-B-207: a `#` of a top-level caption text before the number mark that no name follows would read as the mark.
     */
    private function captionMark(Context $c, int $after): bool
    {
        return isset($this->captionTexts[$c->textPath])
            && ($after < 0 || $after >= 0x80 || strspn(chr($after), Tables::SIGIL_MENTION_CHARS) === 0);
    }

    /**
     * C2-W-095: a sigil before a name, an angle bracket before a target, and the runs smart typography replaces.
     *
     * @param string $value
     * @param int $i
     * @param int $prev The character before this one.
     * @param int $after The character after this one.
     * @param int $next The character after the text.
     * @param \MarkupCarve\Carve\Writer\Context $c
     *
     * @return bool
     */
    private function sigil(string $value, int $i, int $prev, int $after, int $next, Context $c): bool
    {
        return match ($value[$i]) {
            Atom::MENTION, Atom::TAG => !Text::isLetterOrNumber($prev) && Text::sigilName($value, $i, $c, $next),
            Atom::COLON => Text::isLetterOrNumber($prev)
                ? $i === strlen($value) - 1 && $c->extensionNext !== null && $this->read->spellsExtension($c->extensionNext)
                : $this->colonOpens($value, $i, $prev, $c, $next),
            Atom::ANGLE => Text::angle($value, $i, $after, $next, $c)
                || ($after === Atom::EQUALS_CODE && $this->comparisonAlone($value, $i, $prev, $next, $c)),
            Atom::ARROW_RIGHT, Tables::SMART_SOURCES['not_equal'][0] => $after === Atom::EQUALS_CODE
                && $this->comparisonAlone($value, $i, $prev, $next, $c),
            Atom::EQUALS => ($i + 1 === strlen($value) && str_starts_with($c->nextSmart, Atom::EQUALS))
                || (Text::ahead($value, $i + 1, 2, $c, $next) === Atom::EQUALS . Atom::ARROW_RIGHT
                    && !$this->overlongEquals($value, $i)),
            Atom::PLUS => $after === Atom::HYPHEN_CODE && $this->plusMinus($value, $i, $c, $next),
            '(' => strtolower(Text::ahead($value, $i, 4, $c, $next)) === Tables::SMART_SOURCES['trademark'],
            // C2-I-023
            '%' => !$c->inLineBlock && $after === 0x25
                && ($prev === -1 || $prev === 10 || Chars::isSpace($prev) || ($i === 0 && $c->lineStart)),
            default => false,
        };
    }

    private function comparisonAlone(string $value, int $i, int $prev, int $next, Context $c): bool
    {
        $after = $i + 2 < strlen($value) ? ord($value[$i + 2]) : $next;
        if ($after === Atom::ARROW_LEFT_CODE && $this->escapedShaft($value, $i + 2, $next, $c)) {
            $after = -1;
        }
        if ($i === 0 && $c->here > 0 && ($c->flat[$c->here - 1] ?? '') === "\0") {
            $prev = -1;
        }
        if ($i + 2 === strlen($value) && str_starts_with($c->nextSmart, Atom::EQUALS)) {
            return false;
        }
        if ($i + 2 === strlen($value) && $c->here >= 0 && ($c->flat[$c->here + strlen($value)] ?? '') === "\0") {
            $after = -1;
        }

        return ($prev < 0 || $prev >= 128 || !str_contains(Atom::COMPARISON_CHARS, chr($prev)))
            && ($after < 0 || $after >= 128 || !str_contains(Atom::COMPARISON_CHARS, chr($after)));
    }

    /**
     * A backslash before a literal angle separates the preceding comparison from its right flank.
     */
    private function escapedShaft(string $value, int $angle, int $next, Context $c): bool
    {
        if (!isset($value[$angle])) {
            return false;
        }
        $bar = isset($value[$angle + 1]) ? ord($value[$angle + 1]) : $next;

        return ($bar === Atom::HYPHEN_CODE || $bar === Atom::EQUALS_CODE) && Text::angle($value, $angle, $bar, $next, $c);
    }

    private function overlongEquals(string $value, int $i): bool
    {
        $start = $i;
        while ($start > 0 && $value[$start - 1] === Atom::EQUALS) {
            $start--;
        }
        $end = $i + strspn($value, Atom::EQUALS, $i);

        return $end - $start > Atom::ARROW_MAX && (($start > 0 && $value[$start - 1] === Atom::ARROW_LEFT)
            || ($value[$end] ?? '') === Atom::ARROW_RIGHT);
    }

    /**
     * C2-I-117: `+-` reads as the plus-minus sign unless another `+` or `-` of the same text is next to it. A hyphen run
     * after the `+` takes a backslash on its second hyphen (C2-W-099), which may leave the `+-` alone, so the read-back
     * decides that `+` (carve-js `plusHyphen`), as it does for a neighbor behind the text.
     *
     * @param string $value
     * @param int $i
     * @param \MarkupCarve\Carve\Writer\Context $c
     * @param int $next
     *
     * @return bool
     */
    private function plusMinus(string $value, int $i, Context $c, int $next): bool
    {
        if (!Text::plusMinusNeighbor($value, $i, $c, $next)) {
            return true;
        }
        if ($i > 0 && ($value[$i - 1] === Atom::PLUS || $value[$i - 1] === Atom::HYPHEN)) {
            return false;
        }

        return ($value[$i + 2] ?? Atom::HYPHEN) === Atom::HYPHEN && $this->undecided();
    }

    /**
     * C2-W-093, C2-I-047, C2-I-048: a lone `/` or `*` that can open or close, where the leaf holds another one.
     *
     * @param string $value
     * @param int $i
     * @param int $prev
     * @param int $after
     * @param \MarkupCarve\Carve\Writer\Context $c
     *
     * @return bool
     */
    private function pairs(string $value, int $i, int $prev, int $after, Context $c): bool
    {
        $ch = $value[$i];
        if (($c->counts[$ch] ?? 0) < 2) {
            return false;
        }
        if ($this->loneBehindBrace($value, $i, $ch, $c)) {
            return true;
        }
        if (Text::emptyBracedCloser($value, $i, $c)) {
            return false;
        }
        // C2-I-049: a run of two or more is text, counted without the mark a bare brace takes (C2-I-055).
        $run = $this->run($value, $i, $c);
        if ($run === null || $run[1] > $run[0]) {
            return false;
        }
        if ($after >= 0 && Chars::isGlue($after)) {
            return false;
        }
        $open = Marks::canOpen($prev, $after);
        $close = Marks::canClose($prev, $after);
        // C2-I-118: past the depth cap the read-back decides the marks, as in carve-js.
        if ($c->pastCap && ($open || $close)) {
            return $this->undecided();
        }
        if ($c->here < 0) {
            return ($open || $close) && ($c->localPartners[$ch][$i] ?? false);
        }
        $at = $c->here + $i;
        $c->partners ??= $this->flatPartners($c);
        if ($open && $i === strlen($value) - 1 && $this->opensNodeBehind($c, $at, $ch)) {
            return true;
        }

        return ($open || $close) && $this->partner($c, $at, $ch);
    }

    /**
     * Whether the unpaired mark `$ch` at `$at`, the last character of its text, pairs with the node behind it.
     */
    private function opensNodeBehind(Context $c, int $at, string $ch): bool
    {
        $behind = $at + 1;

        return !isset($c->partners[$ch][$at]) && ($c->flat[$behind] ?? '') === "\0"
            && !in_array(
                $c->flatTypes[$behind] ?? null,
                self::KINDS_LINK_IMAGE_AND_3,
                true,
            )
            && (str_contains($c->flatAtoms[$behind] ?? '', $ch) || $this->holdsPairable($c->flatNodes[$behind] ?? null, $ch));
    }

    /**
     * C2-I-055: in the text of a span, a lone mark behind the mark a bare brace takes pairs only with a later one of its
     * kind: one in the text that no brace takes, the span's own closer, or one in a node behind the text.
     */
    private function loneBehindBrace(string $value, int $i, string $ch, Context $c): bool
    {
        if ($i < 2 || $c->here >= 0 || $value[$i - 1] !== $ch || $value[$i - 2] !== Marks::LBRACE || ($value[$i + 1] ?? '') === $ch) {
            return false;
        }
        // C2-I-043: in `{//}` the second mark closes the bare brace's opener, which holds nothing, and pairs with nothing.
        if (($value[$i + 1] ?? '') === Marks::RBRACE) {
            return false;
        }
        $span = $c->spanTexts[$c->textPath] ?? null;
        $lone = $span === null || $span[0] === $ch || $span[1] || Text::bareMarkBehind($value, $i + 1, $ch);
        if ($lone && ($c->escapedAt[$i - 2] ?? false) === true && !Text::pairedBehindEscapedBrace($value, $i, $ch)) {
            return $this->undecided();
        }

        return $lone;
    }

    /**
     * Whether `$node` holds a `$mark` that can open or close: C2-I-047, one between two word characters cannot.
     *
     * @param \MarkupCarve\Carve\Ast\Node|null $node
     * @param string $mark
     *
     * @return bool
     */
    private function holdsPairable(?Node $node, string $mark): bool
    {
        if ($node === null) {
            return false;
        }
        [$closes, , $blocked] = $this->heldMarks($node, $mark);

        return $closes && !$blocked;
    }

    /**
     * Whether the texts of `$node` hold a bare `$mark` that can close a pair opened before it, and one between two word
     * characters (C2-I-047), and whether such a one comes before the first closer, so that the span the closer would
     * end does not form (C2-I-053). The content stands between the marks of its node, and a mark glued before a closing
     * mark of its own kind makes a run, which is text (C2-I-049). A bracketed node keeps its marks to itself.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $mark
     *
     * @return array{0: bool, 1: bool, 2: bool}
     */
    private function heldMarks(Node $node, string $mark): array
    {
        $closes = false;
        $between = false;
        $blocked = false;
        $type = Kinds::of($node);
        $edge = ord(Marks::BARE[$type->value ?? ''] ?? Marks::RBRACE);
        $nodes = $this->read->childList($node);
        $last = array_key_last($nodes);
        foreach ($nodes as $k => $child) {
            $type = Kinds::of($child);
            $value = $type === NodeType::Text ? $this->read->string($child, 'value') : null;
            if ($value !== null) {
                $behind = $k === $last ? $edge : Marks::RBRACE_CODE;
                $this->textMarks($value, $mark, $edge, $behind, $closes, $between, $blocked, $k > array_key_first($nodes));
            } elseif (
                !isset(self::WHOLE[$type->value ?? '']) && !in_array($type, self::KINDS_LINK_IMAGE_AND_3, true)
                && $this->read->children($child) !== null
            ) {
                [$held, $inside, $first] = $this->heldMarks($child, $mark);
                $blocked = $blocked || (!$closes && $first);
                $closes = $closes || $held;
                $between = $between || $inside;
            }
        }

        return [$closes, $between, $blocked];
    }
}
