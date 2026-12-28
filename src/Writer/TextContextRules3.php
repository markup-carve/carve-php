<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use Closure;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Text as ReadonlyText;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Block\LineShapes;
use MarkupCarve\Carve\Block\Markers;
use MarkupCarve\Carve\Block\OutlineSink;
use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Generated\WriterBlocks as Shape;
use MarkupCarve\Carve\Generated\WriterDelimiters as Marks;
use MarkupCarve\Carve\Generated\WriterInline as Atom;
use MarkupCarve\Carve\Generated\WriterPositions as Position;
use MarkupCarve\Carve\Inline\Chars;

/**
 * @phpstan-import-type WriteState from \MarkupCarve\Carve\Writer\Text
 * @internal
 */
trait TextContextRules3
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
     * The marks of one text for `heldMarks()`, between the characters `$edge` before it and `$behind` after it.
     *
     * @param string $value
     * @param string $mark
     * @param int $edge
     * @param int $behind
     * @param bool $closes
     * @param bool $between
     * @param bool $blocked
     * @param bool $afterNode
     */
    private function textMarks(
        string $value,
        string $mark,
        int $edge,
        int $behind,
        bool &$closes,
        bool &$between,
        bool &$blocked,
        bool $afterNode = false,
    ): void {
        $n = strlen($value);
        for ($at = strpos($value, $mark); $at !== false; $at = strpos($value, $mark, $at + 1)) {
            $run = strspn($value, $mark, $at);
            if ($run > 1 || ($at + 1 === $n && $behind === ord($mark))) {
                $at += $run - 1;

                continue;
            }
            // C2-I-060: the mark of a bare brace with no closer behind it is that opener's, and pairs with nothing. With
            // a node behind the text, the brace may take a backslash, which frees its mark.
            $alone = $behind !== Marks::RBRACE_CODE && ($at > 1 || !$afterNode);
            if ($alone && $at > 0 && $value[$at - 1] === Marks::LBRACE && !$this->bracedCloserFrom($value, $at + 2, $mark)) {
                continue;
            }
            $before = $at > 0 ? Chars::before($value, $at) : $edge;
            $after = $at + 1 < $n ? Chars::at($value, $at + 1) : $behind;
            if (Chars::isWord($before) && Chars::isWord($after)) {
                $blocked = $blocked || !$closes;
                $between = true;
            } elseif (Marks::canClose($before, $after)) {
                $closes = true;
            }
        }
    }

    /**
     * Whether the text of `$value` from `$from` holds a braced closer of `$mark`. An empty pair `{//}` in it holds its own
     * closer and forms nothing (C2-I-043, C2-I-057), so its `/}` is no closer for the opener, and the mark of a later
     * braced opener is no closer either (C2-I-055).
     */
    public function bracedCloserFrom(string $value, int $from, string $mark): bool
    {
        // One table per text: a scan per opener made a text of n braced openers cost n² (carve-php fuzz import-djot-slow).
        // Two texts per mark: a run's own text and the later texts it reads after it.
        $tables = $this->closerTables[$mark] ?? [];
        foreach ($tables as [$text, $table]) {
            if ($text === $value) {
                return ($table[$from] ?? '0') === '1';
            }
        }
        $table = Text::closerTable($value, $mark);
        $this->closerTables[$mark] = [[$value, $table], ...array_slice($tables, 0, 1)];

        return ($table[$from] ?? '0') === '1';
    }

    /**
     * C2-I-047: an opener pairs only with a mark after it that can close, and a closer only with one before it that
     * can open. A node that is not read whole may hold one. The first opener and the last closer of each mark in the
     * leaf are found once.
     *
     * @param \MarkupCarve\Carve\Writer\Context $c
     * @param int $at
     * @param string $ch
     *
     * @return bool
     */
    private function partner(Context $c, int $at, string $ch): bool
    {
        $c->partners ??= $this->flatPartners($c);
        $paired = $c->partners[$ch][$at] ?? null;

        return $paired === true || ($paired === false && $this->undecided());
    }

    /**
     * The pairs of the leaf's own text. C2-I-055, C2-I-058: a mark glued behind a `{` that stays bare is the mark of a
     * braced opener and pairs with no bare mark; the brace takes the backslash only where a closer of that mark follows.
     *
     * @return array<string, array<int, bool>>
     */
    private function flatPartners(Context $c): array
    {
        $flat = (string)$c->flat;

        return $this->pairedMarks(
            $flat,
            $c->flatTypes,
            $c->flatNodes,
            fn (int $at): bool => !$this->closerFollows($flat, $at, $flat[$at], $c),
        );
    }

    /**
     * Pair bare marks with the same flanking and nearest-opener rule as the reader. Only a bracketed node bounds the
     * delimiter stack (C2-I-007): a text bracket either forms nothing or takes a backslash. An opener a node takes
     * across a text bracket is marked false: the reader may pair the bracket's content first, so the read-back decides.
     *
     * @param string $text
     * @param array<int, \MarkupCarve\Carve\Ast\NodeType|null> $types
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param \Closure(int): bool|null $braced Whether the mark at an offset behind a `{` is the mark of a braced opener.
     * @param string $behind The character written behind the text, read for flanking and runs only.
     *
     * @return array<string, array<int, bool>>
     */
    private function pairedMarks(
        string $text,
        array $types = [],
        array $nodes = [],
        ?Closure $braced = null,
        string $behind = '',
    ): array {
        $paired = array_fill_keys(Marks::BARE, []);
        $open = $paired;
        $bracedOpen = $paired;
        $inner = array_fill_keys(Marks::BARE, -1);
        $bracket = -1;
        $n = strlen($text);
        $text .= $behind;
        for ($at = 0; $at < $n; $at++) {
            $ch = $text[$at];
            if ($ch === "\0") {
                $before = Chars::before($text, $at);
                $this->pairNode($types[$at] ?? null, $nodes[$at] ?? null, $open, $paired, $inner, $at, $bracket, $before);

                continue;
            }
            if ($ch === Atom::OPEN || $ch === Atom::CLOSE) {
                $bracket = $at;

                continue;
            }
            if (!isset(Tables::BARE_DELIMITERS[$ch])) {
                continue;
            }
            // C2-I-047, C2-I-048: the flanking tests read code points, not the bytes of a UTF-8 sequence.
            $before = Chars::before($text, $at);
            $after = Chars::at($text, $at + 1);
            // C2-I-049: the mark a bare brace takes as a braced opener does not count for the run behind it.
            $behindBraced = $braced !== null && $at > 1 && $text[$at - 1] === $ch && $text[$at - 2] === Marks::LBRACE && $braced($at - 1);
            if (
                Text::bracedToken($at, $before, $after, $braced, $bracedOpen[$ch], $open)
                || ($at > 0 && $text[$at - 1] === $ch && !$behindBraced) || ($text[$at + 1] ?? '') === $ch
                || ($after >= 0 && Chars::isGlue($after))
            ) {
                continue;
            }
            $canOpen = Marks::canOpen($before, $after);
            $canClose = Marks::canClose($before, $after);
            if (Chars::isWord($before) && Chars::isWord($after)) {
                $inner[$ch] = $at;
            } elseif ($canClose && $open[$ch] !== []) {
                $from = array_pop($open[$ch]);
                // C2-I-053: a span that holds its own mark between two word characters does not form.
                if ($inner[$ch] < $from) {
                    $paired[$ch][$from] = true;
                }
            } elseif ($canOpen) {
                $open[$ch][] = $at;
            }
        }

        return $paired;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\NodeType|null $type
     * @param \MarkupCarve\Carve\Ast\Node|null $node
     * @param array<string, array<int>> $open
     * @param array<string, array<int, bool>> $paired
     * @param array<string, int> $inner The last offset of each mark between two word characters.
     * @param int $at The offset of the node.
     * @param int $bracket The offset of the last text bracket.
     * @param int $before The byte before the node.
     */
    private function pairNode(
        ?NodeType $type,
        ?Node $node,
        array &$open,
        array &$paired,
        array &$inner,
        int $at,
        int $bracket,
        int $before,
    ): void {
        // A bracketed node bounds the delimiter stack. Its marks cannot close
        // a pair opened in text outside its bracketed spelling.
        if (
            $type === null || $node === null || isset(self::WHOLE[$type->value])
            || in_array($type, self::KINDS_LINK_IMAGE_AND_3, true)
        ) {
            return;
        }
        $closes = !$this->opensOnly($node, $before);
        foreach (Marks::BARE as $mark) {
            // C2-I-047: a held mark between two word characters closes nothing; C2-I-053: it keeps an outer span of
            // its mark from forming.
            [$held, $between, $blocked] = $this->heldMarks($node, $mark);
            if ($between) {
                $inner[$mark] = $at;
            }
            $own = $closes && $before !== ord($mark)
                && (Marks::BARE[$type->value] ?? null) === $mark;
            if ($open[$mark] !== [] && ($held && ($before !== ord($mark) || $this->braceHolds($node, $mark)) || $own)) {
                $from = array_pop($open[$mark]);
                // C2-I-060: behind a text `{` the node's own opener is a braced one, which closes nothing; the read-back
                // decides.
                $paired[$mark][$from] = $from > $bracket && !($held && $blocked) && !($own && !$held && $before === Marks::LBRACE_CODE);
            }
        }
    }

    /**
     * C2-W-099: in a run of two or more hyphens every second one takes a backslash, starting with the second; a run
     * glued to a dash of the tree before it counts that dash's hyphens (C2-W-125 case four), and a run glued to one
     * after it ends with an escaped hyphen.
     *
     * @param string $value
     * @param int $i
     * @param \MarkupCarve\Carve\Writer\Context $c
     * @param int $next
     *
     * @return bool
     */
    private function hyphen(string $value, int $i, Context $c, int $next): bool
    {
        [$start, $end] = $this->bounds($value, $i);
        $n = strlen($value);
        if (
            $end - $start + 1 > Atom::ARROW_MAX && (($value[$start - 1] ?? '') === Atom::ARROW_LEFT
            || ($value[$end + 1] ?? '') === Atom::ARROW_RIGHT)
        ) {
            return false;
        }
        $before = $c->hyphensBefore > 0 ? $c->hyphensBefore : ($c->last === Atom::HYPHEN_CODE ? 1 : 0);
        $offset = $i - $start + ($start === 0 ? $before : 0);
        $glued = $end === $n - 1 && $next === Atom::HYPHEN_CODE && !$c->hyphenAfter;
        if ($end === $start && $offset === 0 && !$glued) {
            return false;
        }
        // A run glued to the hyphen of the parent's mark, `{-` or `-}`, may not join it; the read-back decides.
        if (($start === 0 && $c->hyphensBefore === 0 && $c->last === Atom::HYPHEN_CODE) || ($glued && $c->lastInContent)) {
            return $this->undecided();
        }

        return $offset % 2 === Position::HYPHEN_OFFSET || ($glued && $i - $end === Position::TREE_DASH_OFFSET);
    }

    /**
     * C2-W-016: whether an emitted line of a verbatim leaf opens a block in its paragraph owner. The first-line option
     * also checks a span whose opening run starts a block at the paragraph's column.
     *
     * @param string $line
     * @param \MarkupCarve\Carve\Writer\Context|null $context
     * @param bool $first
     *
     * @return bool
     */
    public function opensBlock(string $line, ?Context $context = null, bool $first = false): bool
    {
        $line = ltrim($line, " \t");
        // C2-B-108: a backtick run with a backtick in its info string opens no fence.
        if ($line === '' || (strspn($line, Shape::TICK) >= Shape::CODE_MIN && LineShapes::codeFence($line, 0, strlen($line)) !== null)) {
            return true;
        }
        if ($context !== null && str_starts_with($line, Shape::LINE_COMMENT)) {
            return true;
        }
        if ($context === null) {
            $c = new Context();
            $c->lineStart = true;
            $c->last = 10;
            $c->owner = 'body';

            return $this->lineStartMark($line . ' ', $c, 0) >= 0;
        }
        // A verbatim continuation cannot take a caption or inherit a block opened in the preceding text.
        if (!$first && $line[0] === Shape::CAPTION) {
            return false;
        }
        $c = clone $context;
        $c->prevOpenedLine = null;
        $c->lineTail = null;
        $c->lineStart = true;
        $c->last = $first ? -1 : 10;

        return $this->lineStartMark($line, $c, 10) >= 0;
    }

    /**
     * C2-W-092: the offset of the character that keeps a line of text from opening a block, or -1. The first line of a
     * paragraph is tested for every block opener, by the parse of that line; a later line only for the interrupters
     * its owner admits.
     *
     * @param string $value
     * @param \MarkupCarve\Carve\Writer\Context $c
     * @param int $next
     *
     * @return int
     */
    private function lineStartMark(string $value, Context $c, int $next): int
    {
        $c->behindMarker = [];
        $c->caretLine = false;
        if (!Text::canOpenBlockAtLineStart($value, $c)) {
            return -1;
        }
        $tail = $c->lineTail ?? (in_array($next, [-1, 10], true) ? null : $this->restOfLine($value, $c));
        if ($tail === null && $next === Atom::ESCAPE_CODE) {
            $tail = Text::hardBreakTail($value, $c);
        }
        $eol = $tail !== null || in_array($next, [-1, 10], true);
        $line = $tail !== null ? $value . $tail : ($eol ? $value : $value . 'x');
        $value = $tail !== null ? $line : $value;
        // C2-I-002: a reader drops the blanks that start a line, so the opener behind them opens the block.
        $lead = strspn($value, " \t");
        if ($lead === 0 || $lead === strlen($value) || $this->opensAtColumnZero(substr($value, $lead), $c)) {
            return $this->openerMark($value, $line, $eol, $tail !== null, $c, $next);
        }
        $mark = $this->openerMark(substr($value, $lead), substr($line, $lead), $eol, $tail !== null, $c, $next);
        $c->behindMarker = $this->movedMarks($c->behindMarker, $lead);

        return $mark < 0 ? $mark : $mark + $lead;
    }

    /**
     * @param array<int, true> $marks
     * @param int $by
     *
     * @return array<int, true>
     */
    private function movedMarks(array $marks, int $by): array
    {
        $moved = [];
        foreach ($marks as $at => $mark) {
            $moved[$at + $by] = $mark;
        }

        return $moved;
    }

    /**
     * Whether the line can only be a definition or a caption, which no blank stands before. Below the attribute line of
     * its paragraph a caption line reads behind blanks too.
     */
    private function opensAtColumnZero(string $line, Context $c): bool
    {
        return $line[0] === Atom::OPEN || str_starts_with($line, Shape::ABBREVIATION)
            || ($line[0] === Shape::CAPTION && !($c->attributed && $c->last === -1));
    }

    /**
     * `lineStartMark()` of a line without leading blanks.
     *
     * @param string $value
     * @param string $line The whole line, as far as it is known.
     * @param bool $eol Whether the line ends where `$line` does.
     * @param bool $hasTail Whether `$line` goes on behind the text.
     * @param \MarkupCarve\Carve\Writer\Context $c
     * @param int $next
     */
    private function openerMark(string $value, string $line, bool $eol, bool $hasTail, Context $c, int $next): int
    {
        // C2-B-190: at the cap these marker-shaped lines remain paragraph text.
        if ($this->cappedQuoteText($line, $c) || $this->cappedFenceText($line, $c)) {
            return -1;
        }
        // C2-B-125: past the block cap a lone `+` line can attach to a colon line the cap left as text.
        if ($c->blockDepth >= Tables::BLOCK_DEPTH && !$c->inQuote && rtrim($line, " \t") === Shape::CONTINUE) {
            return 0;
        }
        if (Text::anyLine($value, $line, $eol, $c->last === -1, $next === 10 || $c->attributed)) {
            $c->openedLine = $line;
            $c->behindMarker = $this->markerLineOpeners($line, $c);

            return 0;
        }
        // C2-B-238: a tail spells other nodes approximately, so a leaf extension shape is left to the written line.
        if ($hasTail && str_starts_with($line, Shape::TERM) && LineShapes::leafExtension($line, 0, strlen($line)) !== null) {
            return -1;
        }
        $mark = $this->lineMark($line, $eol, $c);
        if ($mark >= 0 && $mark < strlen($line) - 1) {
            $c->behindMarker = $this->nestedOpeners($line, $mark, $c);
        }

        return $mark;
    }

    private function cappedQuoteText(string $line, Context $context): bool
    {
        return $context->owner === 'quote'
            && $line[0] === Shape::QUOTE
            && $context->atBlockCap();
    }

    private function cappedFenceText(string $line, Context $context): bool
    {
        return $context->blockDepth >= Tables::BLOCK_DEPTH
            && $context->owner === 'quote'
            && !$context->hasFencedAncestor
            && $line[0] === Shape::COLON
            && LineShapes::isFenceLine($line, 0, strlen($line));
    }

    /**
     * C2-W-093: the marks of a text inside a node that pair, read across the content that holds the text, so a mark
     * of a sibling node can take its partner.
     *
     * @param string $value
     * @param \MarkupCarve\Carve\Writer\Context $c
     *
     * @return array<string, array<int, bool>>
     */
    private function siblingPartners(string $value, Context $c): array
    {
        $at = $c->siblings['at'][$c->textPath] ?? null;
        if ($c->siblings === null || $at === null || substr_compare($c->siblings['flat'], $value, $at, strlen($value)) !== 0) {
            return $this->pairedMarks($value);
        }
        // C2-I-049: the closing mark of a span stands behind its content, and a mark glued before it makes a run.
        $c->siblings['partners'] ??= $this->pairedMarks(
            $c->siblings['flat'],
            $c->siblings['types'],
            $c->siblings['nodes'],
            null,
            isset(Marks::BARE_CODES[$c->siblings['next']]) ? chr($c->siblings['next']) : '',
        );
        $local = [];
        foreach ($c->siblings['partners'] as $mark => $offsets) {
            foreach ($offsets as $offset => $paired) {
                if ($offset >= $at && $offset < $at + strlen($value)) {
                    $local[$mark][$offset - $at] = $paired || $this->undecided();
                }
            }
        }

        return $local;
    }

    /**
     * The first line of a paragraph opens a block where its parse alone is no single paragraph. C2-W-090: the backslash
     * stands before the first punctuation character of the opener, the delimiter of an ordered marker.
     *
     * @param string $line
     * @param \MarkupCarve\Carve\Writer\Context $c
     *
     * @return int
     */
    private function firstLine(string $line, Context $c): int
    {
        $ch = $line[0];
        // C2-B-190: a marker opens both a list and its first item. The local line parse below starts at depth zero,
        // so it cannot decide whether those two containers fit around this paragraph.
        if (
            $c->blockDepth + $c->untrackedDepth + 2 > Tables::BLOCK_DEPTH
            && !Markers::quickReject($line, 0, strlen($line))
            && Markers::read($line, 0, strlen($line)) !== null
        ) {
            return -1;
        }
        // C2-B-046: behind the marker of an item, a box shape would read as its task box.
        if ($c->boxLead && preg_match('/^\[(.)\] [ \t]*[^ \t]/', $line, $m) === 1 && isset(Tables::TASK_MARKS[$m[1]])) {
            return 0;
        }
        if (!str_contains(self::LINE_OPENERS, $ch) && (!ctype_alnum($ch) || Markers::quickReject($line, 0, strlen($line)))) {
            return -1;
        }
        // Include and attribute lines are handled by anyLine(). No other block starts with a brace.
        if ($ch === Marks::LBRACE) {
            return -1;
        }
        // C2-W-121
        if ($ch === Shape::COLON && $c->afterDescriptions && in_array($line[1] ?? '', [' ', "\t", ''], true)) {
            return 0;
        }
        if ($ch === Atom::OPEN && $c->owner === 'top' && $this->definitionTitleLine($line)) {
            return 0;
        }
        $c->writerState?->chargeRepair($c->textPath, 'first-line', $line . "\n");
        [$count, $type] = $this->blockRead($line . "\n");
        if ($count === 1 && $type === 'paragraph') {
            return -1;
        }
        if ($this->hyphenRunStaysParagraph($line, $c)) {
            return 1;
        }
        // C2-B-081: a definition shape opens a definition only at column 0.
        if ($c->owner !== 'top' && isset(self::DEFINITIONS[$type])) {
            return -1;
        }

        return ctype_alnum($ch) ? strcspn($line, self::PUNCT) : 0;
    }

    /**
     * A definition-shaped text line with a closed title quote keeps its literal opening bracket visible.
     */
    private function definitionTitleLine(string $line): bool
    {
        if (($line[0] ?? '') !== Atom::OPEN || ($line[1] ?? '') === Atom::CARET) {
            return false;
        }
        $end = LineShapes::labelEnd($line, 1, strlen($line));
        if (
            $end <= 1 || trim(substr($line, 1, $end - 1)) === ''
            || ($line[$end + 1] ?? '') !== Shape::DEFINITION_END || ($line[$end + 2] ?? '') !== ' '
        ) {
            return false;
        }
        $tail = ltrim(substr($line, $end + 2), " \t");
        $destination = strcspn($tail, " \t");
        if ($destination === 0 || ($tail[$destination] ?? '') !== ' ') {
            return false;
        }
        $title = rtrim(ltrim(substr($tail, $destination), " \t"), " \t");
        $quote = ($title[0] ?? '') === Atom::ESCAPE ? ($title[1] ?? '') : ($title[0] ?? '');
        if (!isset(Shape::LINK_QUOTES[$quote]) || !str_ends_with($title, $quote)) {
            return false;
        }
        $slashes = 0;
        for ($at = strlen($title) - 2; $at >= 0 && $title[$at] === Atom::ESCAPE; $at--) {
            $slashes++;
        }

        return $slashes % 2 === 0;
    }

    /**
     * The mark of a line that `anyLine()` leaves open, as a first or a later line of its paragraph.
     *
     * @param string $line
     * @param bool $eol
     * @param \MarkupCarve\Carve\Writer\Context $c
     *
     * @return int
     */
    private function lineMark(string $line, bool $eol, Context $c): int
    {
        $mark = $this->caretLineMark($line, $c)
            ?? ($c->last === -1 ? $this->firstLine($line, $c) : $this->laterLine($line, $eol, $c));
        if ($mark < 0 && $c->last !== -1 && $this->opensBehind($c->prevOpenedLine, $line, $c->indentedLines)) {
            $mark = $this->firstLine($line, $c);
        } elseif ($mark < 0 && $c->last !== -1 && $this->belowAttributeLine($c->prevOpenedLine, $line, $c)) {
            // C2-W-088: bare, the attribute line attaches to the block this line starts, which may report its own kind.
            $this->undecided();
        }
        $c->openedLine = $mark >= 0 ? $line : null;

        return $mark;
    }

    /**
     * Whether the line before is an attribute line and this line opens a block as a first line would.
     *
     * @param string|null $before
     * @param string $line
     * @param \MarkupCarve\Carve\Writer\Context $c
     *
     * @return bool
     */
    private function belowAttributeLine(?string $before, string $line, Context $c): bool
    {
        return $before !== null && str_starts_with($before, Marks::LBRACE) && $this->firstLine($line, $c) >= 0;
    }

    /**
     * C2-W-088: the bare parse reads the line before as a block of its own, so a line behind it that the parse does not
     * take into that block can open a block too, and is then tested as a first line.
     *
     * @param string|null $before The line before, where it took a backslash as a block opener.
     * @param string $line
     * @param bool $indented The written line starts with a blank, which refuses a plus on the line before (C2-B-244).
     *
     * @return bool
     */
    private function opensBehind(?string $before, string $line, bool $indented): bool
    {
        if ($before === null) {
            return false;
        }
        if ($indented && preg_match('/[ \t]\+[ \t]*$/', $before) === 1) {
            $before = (string)preg_replace('/\+([ \t]*)$/', '\\\\+$1', $before);
        }
        $key = $before . "\n" . $line;
        if (!isset($this->behindReads[$key])) {
            $both = (new ReadbackParse())->tree($key . "\n")->children;
            $last = $both[count($both) - 1] ?? null;
            if (count($this->behindReads) >= 256) {
                $this->behindReads = [];
            }
            $this->behindReads[$key] = $last !== null && $last->type() !== NodeType::Paragraph
                && count($both) > count((new ReadbackParse())->tree($before . "\n")->children);
        }

        return $this->behindReads[$key];
    }

    /**
     * C2-W-090: in a hyphen run the backslash stands before the second hyphen, where that keeps the line a paragraph.
     *
     * @param string $line
     * @param \MarkupCarve\Carve\Writer\Context $c
     *
     * @return bool
     */
    private function hyphenRunStaysParagraph(string $line, Context $c): bool
    {
        if (!str_starts_with($line, Tables::SMART_SOURCES['en_dash'])) {
            return false;
        }
        $escaped = '-\\' . substr($line, 1) . "\n";
        $c->writerState?->chargeRepair($c->textPath, 'first-line-hyphen', $escaped);
        [$count, $type] = $this->blockRead($escaped);

        return $count === 1 && $type === 'paragraph';
    }

    /**
     * Drops the kept `blockRead()` results, so each outer write starts without those of the last.
     */
    public function forgetBlockReads(): void
    {
        $this->blockReads = [];
    }

    /**
     * The number of top blocks a line parses to and the type of the first. The rounds of a leaf, and each write of
     * a document, test the same lines again, so the reads are kept (carve-php#5704, carve-php#5917).
     *
     * @return array{int, string}
     */
    private function blockRead(string $source): array
    {
        $read = $this->blockReads[$source] ?? null;
        if ($read !== null) {
            return $read;
        }
        // The top blocks are the block pass's; the inline pass and resolution only fill and annotate them. An include
        // is expanded after the block pass, so that line takes the whole parse.
        [$outline, , $include] = OutlineSink::read($source);
        if ($include) {
            $children = (new ReadbackParse())->tree($source)->children;
            $read = [count($children), isset($children[0]) ? $children[0]->type()->value : ''];
        } else {
            $read = [count($outline->children), isset($outline->children[0]) ? $outline->children[0]->type->value : ''];
        }
        if (count($this->blockReads) >= self::BLOCK_READS) {
            $this->blockReads = [];
        }
        if (strlen($source) <= 1024) {
            $this->blockReads[$source] = $read;
        }

        return $read;
    }

    /**
     * A later line interrupts its paragraph by a caption mark, and, inside an item, a description or a footnote, by a
     * list marker or a description mark (C2-B-015 to C2-B-018).
     *
     * @param string $line
     * @param bool $eol
     * @param \MarkupCarve\Carve\Writer\Context $c
     *
     * @return int
     */
    private function laterLine(string $line, bool $eol, Context $c): int
    {
        $ch = $line[0];
        $gap = in_array($line[1] ?? '', [' ', "\t", ''], true);
        if ($ch === Shape::CAPTION) {
            // C2-B-146: the mark needs content behind it. C2-B-017, C2-B-147: below paragraph text a caption line is
            // text; only a paragraph that may still be a block image or display math takes one, which the read-back decides.
            if (!$gap || (($line[1] ?? '') !== "\t" && trim(substr($line, 1), " \t") === '') || !Text::mayTakeCaption($c)) {
                return -1;
            }

            return $this->undecided() ? 0 : -1;
        }
        if (!in_array($c->owner, ['body', 'description'], true)) {
            return -1;
        }
        // C2-B-190: the writer depth omits the enclosing list frame; a marker at the body's content column would
        // open a new list and item in the reader, which counts all three frames.
        if ($c->blockDepth + $c->untrackedDepth + 2 > Tables::BLOCK_DEPTH) {
            return -1;
        }
        if (Markers::quickReject($line, 0, strlen($line))) {
            return -1;
        }
        $marker = Markers::read($line, 0, strlen($line));
        // C2-B-015, C2-B-056: below a paragraph only a bullet or the value 1 opens a list.
        if ($marker === null || ($marker->ordered && $marker->value !== 1 && $marker->value !== -1)) {
            return -1;
        }

        return ctype_alnum($ch) ? strcspn($line, self::PUNCT) : 0;
    }

    /**
     * A span behind its own mark is braced: only a mark of its content that can open or close reaches a pair outside.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $mark
     *
     * @return bool
     */
    private function braceHolds(Node $node, string $mark): bool
    {
        $type = $this->read->kind($node);
        if ((Marks::BARE[$type->value ?? ''] ?? null) !== $mark) {
            return true;
        }

        return $this->inline()->holdsMark($this->read->childList($node), $mark, false);
    }

    /**
     * C2-I-047: the opening mark of a span after a space, or before a word character, cannot close a pair. A span that
     * takes its braced form whatever its escapes (C2-W-069, C2-W-070) has a braced opener, which closes nothing either.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param int $before
     */
    private function opensOnly(Node $node, int $before): bool
    {
        if (Chars::isSpace($before) || $this->inline()->bracedAlways($node, $before)) {
            return true;
        }
        $first = $this->read->childList($node)[0] ?? null;
        $value = $first instanceof ReadonlyText ? $this->read->value($first) : '';

        return $value !== '' && Chars::isWord(Chars::at($value, 0));
    }
}
