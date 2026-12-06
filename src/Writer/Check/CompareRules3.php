<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Generated\WriterTables;

/**
 * @internal
 */
trait CompareRules3
{
    /**
     * The backtick at `at` of the text `node` opened the code span `a`, which has no closing run: each backtick of the
     * run is escaped in turn (C2-I-017), placed in one round.
     *
     * @param \MarkupCarve\Carve\Writer\Check\Check $c
     * @param \MarkupCarve\Carve\Writer\Check\Node $node
     * @param int $at
     * @param \MarkupCarve\Carve\Writer\Check\Node $a
     * @param array{array<int, int>, int}|null $index
     */
    private static function escapeBackticks(Check $c, Node $node, int $at, Node $a, ?array $index): void
    {
        $source = $c->source;
        $value = $node->value ?? '';
        $run = $at;
        while (($value[$run] ?? '') === '`') {
            $run++;
        }
        if ($source === null) {
            return;
        }
        if ($a->start === null || $index === null) {
            self::escapeFollowingRuns($c, $node, $run, $run - $at);

            return;
        }
        $from = $index[0][$a->start] ?? strlen($source);
        $start = strpos($source, '`', min($from, strlen($source)));
        if ($start === false) {
            return;
        }
        $end = $start + $run - $at;
        while ($start < $end && ($source[$start] ?? '') === '`') {
            $start++;
        }
        if ($start !== $end || ($source[$end] ?? '') === '`' || $index[1] >= $end) {
            return;
        }
        for ($k = $at + 1; $k < $run; $k++) {
            self::escapeAt($c, $node, $k);
        }
    }

    /**
     * Extends the escapes of `chains` that this round places by the escapes the procedure would place behind each.
     */
    public static function extendChains(Check $c): void
    {
        if ($c->chains === []) {
            return;
        }
        $placed = [];
        foreach ($c->escapes as $escape) {
            $placed[spl_object_id($escape->node)][$escape->at] = true;
        }
        $offsets = [];
        foreach ($c->chains as [$node, $at, $a]) {
            if (isset($placed[spl_object_id($node)][$at]) && ($node->value ?? '')[$at] === '`' && $a->start !== null) {
                $offsets[] = $a->start;
            }
        }
        $index = $c->source === null || $offsets === [] ? null : self::backtickIndex($c->source, $offsets);
        foreach ($c->chains as [$node, $at, $a]) {
            if (!isset($placed[spl_object_id($node)][$at])) {
                continue;
            }
            if (($node->value ?? '')[$at] === '`') {
                self::escapeBackticks($c, $node, $at, $a, $index);
            } else {
                self::escapeBrackets($c, $node, $at, $a);
            }
        }
    }

    public static function isPaired(Node $node): bool
    {
        return $node->kind === NodeType::Emphasis || $node->kind === NodeType::Strong;
    }

    /**
     * `escapeMark` for the closing mark of a node that ended early; the escape is kept as one of `c.closers`.
     *
     * @param \MarkupCarve\Carve\Writer\Check\Check $c
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $nodes
     * @param string $mark
     * @param int $from
     * @param int $start
     */
    public static function escapeCloser(Check $c, array $nodes, int $start, int $from, string $mark): bool
    {
        if (!self::escapeMark($c, $nodes, $start, $from, $mark)) {
            return false;
        }
        Check::add($c->closers, $c->last());

        return true;
    }

    /**
     * Asks for a backslash before the first bare `mark` in the text below `nodes`, from the offset `from` of the first
     * node on.
     *
     * @param \MarkupCarve\Carve\Writer\Check\Check $c
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $nodes
     * @param string $mark
     * @param int $from
     * @param int $start
     */
    public static function escapeMark(Check $c, array $nodes, int $start, int $from, string $mark): bool
    {
        $nodesCount = count($nodes);
        for ($at = $start; $at < $nodesCount; $at++) {
            $node = $nodes[$at];
            if ($node->kind !== NodeType::Text) {
                // C2-A-175: ruby pair text takes the escapes of a bracket, not those of a paired mark.
                $content = $mark === '[' || $mark === ']' ? $node->writtenInlines() : $node->children();
                if (self::escapeMark($c, $content, 0, 0, $mark)) {
                    return true;
                }

                continue;
            }
            $value = $node->value ?? '';
            $begin = $at === $start ? $from : 0;
            for ($k = $begin > strlen($value) ? false : strpos($value, $mark, $begin); $k !== false; $k = strpos($value, $mark, $k + 1)) {
                if (self::escapeAt($c, $node, $k)) {
                    return true;
                }
                if ($k + 1 > strlen($value)) {
                    break;
                }
            }
        }

        return false;
    }

    /**
     * The content of an emphasis or strong node ended in the parse at the offset `vi` of `es[i]`: a delimiter in the
     * content closed it. C2-W-069: the braced form holds such content; where the node is braced already, the
     * delimiter takes a backslash (C2-W-093).
     *
     * @param \MarkupCarve\Carve\Writer\Check\Check $c
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $es
     * @param \MarkupCarve\Carve\Writer\Check\Node $owner
     * @param int $vi
     * @param int $i
     */
    private static function closedEarly(Check $c, array $es, int $i, int $vi, Node $owner): void
    {
        $mark = self::CLOSING_MARKS[$owner->type] ?? null;
        if (self::isPaired($owner) && self::hasOtherForm($c, $owner)) {
            self::changeForm($c, $owner);
        } elseif ($mark !== null && self::escapeCloser($c, $es, $i, $vi, $mark)) {
            $c->cut = true;
            if (self::isPaired($owner)) {
                $c->earlyClosers[] = [$owner, $c->last()];
            }
        } else {
            $c->losses[] = [$owner, null];
        }
    }

    /**
     * The start of the line that ended the leaf, from the first line `from` that the parse does not hold. C2-B-102.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $es
     * @param int $from
     */
    private static function openerLine(array $es, int $from): int
    {
        $at = $from;
        $esCount = count($es);
        while ($at + 2 < $esCount && self::isBraceLine($es[$at]) && $es[$at + 1]->isBreak()) {
            $at += 2;
        }

        return $at;
    }

    private static function isBraceLine(?Node $node): bool
    {
        return $node?->kind === NodeType::Text && str_starts_with($node->value ?? '', '{') && str_ends_with($node->value ?? '', '}');
    }

    /**
     * The content of `owner` ended in the parse before the expected node `es[i]`.
     *
     * @param \MarkupCarve\Carve\Writer\Check\Check $c
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $es
     * @param \MarkupCarve\Carve\Writer\Check\Node $owner
     * @param int $i
     */
    private static function endedEarly(Check $c, array $es, int $i, Node $owner): void
    {
        $here = $es[$i] ?? null;
        // C2-W-016: a line that holds only a CR, and spaces, is a blank line once the line ending takes the CR.
        $line = $here?->isBreak() === true ? ($es[$i + 1] ?? null) : null;
        if ($line?->kind === NodeType::Text && self::endsLineWithCr($line->value ?? '', 0)) {
            $c->losses[] = [$line, 'value'];

            return;
        }
        // C2-W-097: a backslash at the end of the text before took the markup of this node.
        if ($i > 0 && $here?->isBreak() !== true && self::escapeEnd($c, self::lastText($es[$i - 1]), false)) {
            return;
        }
        // C2-W-026, C2-W-092: the content ended at the start of a line, which opened a block.
        if ($i > 0 && $es[$i - 1]->isBreak()) {
            self::escapeLineStart($c, $es, self::openerLine($es, $i), $owner);
        } elseif (isset(self::CLOSING_MARKS[$owner->type])) {
            self::closedEarly($c, $es, $i, 0, $owner);
        } elseif ($here?->isBreak() === true && $i + 1 < count($es)) {
            self::escapeLineStart($c, $es, self::openerLine($es, $i + 1), $owner);
        } else {
            $c->losses[] = [$here ?? $owner, null];
        }
    }

    /**
     * C2-W-125, case six: the escape just placed is of the closing mark that starts the text `es[i]` behind a node.
     *
     * @param \MarkupCarve\Carve\Writer\Check\Check $c
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $es
     * @param int $i
     */
    private static function markLengthening(Check $c, array $es, int $i): void
    {
        if ($i > 0 && self::startsWithCloser($es[$i - 1], $es[$i] ?? null)) {
            $escape = $c->last();
            Check::add($c->lengthening, $escape);
            if (self::isPaired($es[$i - 1])) {
                Check::add($c->pairedLengthening, $escape);
            }
        }
    }

    /**
     * Steps over the characters that the expected text `e` and the parsed text `a` share at the cursor.
     *
     * @param \MarkupCarve\Carve\Writer\Check\Check $c
     * @param \MarkupCarve\Carve\Writer\Check\Node $e
     * @param \MarkupCarve\Carve\Writer\Check\Node $a
     * @param \MarkupCarve\Carve\Writer\Check\Cursor $at
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $es
     * @param \MarkupCarve\Carve\Writer\Check\Node $owner
     */
    private static function matchCharacters(Check $c, Node $e, Node $a, Cursor $at, array $es, Node $owner): bool
    {
        $value = $e->value ?? '';
        $other = $a->value ?? '';
        $length = min(strlen($value) - $at->vi, strlen($other) - $at->aj);
        for ($k = 0; $k < $length; $k++) {
            if ($value[$at->vi + $k] === $other[$at->aj + $k]) {
                continue;
            }
            // C2-W-125: behind a content that ended early the parse holds the rest of that content as text.
            if ($c->cut) {
                return false;
            }
            // C2-W-124, C2-W-091: the blanks that start a line are dropped by the parse.
            if (self::isBlank($value[$at->vi + $k]) && self::atLineStart($e, $es, $at->i, $at->vi + $k, $owner)) {
                $c->losses[] = [$e, 'value'];
                $at->vi += $k;
                $at->aj += $k;
                while (self::isBlank($value[$at->vi] ?? '')) {
                    $at->vi++;
                }

                return self::matchCharacters($c, $e, $a, $at, $es, $owner);
            }
            // The parse read a character of the text as markup, such as a backslash before punctuation (C2-W-097).
            if (!self::escapeAt($c, $e, $at->vi + $k)) {
                self::differingCharacter($c, $e, $other, $at, $k);
            } elseif ($at->vi + $k === 0) {
                self::markLengthening($c, $es, $at->i);
            }

            return false;
        }
        $at->vi += max(0, $length);
        $at->aj += max(0, $length);
        if ($at->aj === strlen($other)) {
            $at->j++;
            $at->aj = 0;
        }

        return true;
    }

    /**
     * C2-I-089: a footnote reference shape in a note reads as its source, its backslashes too, so its bracket takes one.
     */
    private static function differingCharacter(Check $c, Node $e, string $other, Cursor $at, int $k): void
    {
        if (($other[$at->aj + $k] ?? '') !== '\\' || !self::escapeNoteReference($c, $e, $at->vi + $k)) {
            $c->losses[] = [$e, 'value'];
        }
    }

    /**
     * C2-I-089: escapes the `[` of the earliest `[^` before `to` in `node` whose label is still open at `to`.
     */
    private static function escapeNoteReference(Check $c, Node $node, int $to): bool
    {
        $value = $node->value ?? '';
        $open = -1;
        for ($at = 0; $at < $to; $at++) {
            $code = $value[$at] ?? '';
            if ($code === '\\') {
                $at++;
            } elseif ($code === ']') {
                $open = -1;
            } elseif ($open < 0 && $code === '[' && ($value[$at + 1] ?? '') === '^' && !self::isEscaped($c, $node, $at)) {
                $open = $at;
            }
        }

        return $open >= 0 && self::escapeAt($c, $node, $open);
    }

    /**
     * The parse ended inside the text node `es[at.i]` of `owner`.
     *
     * @param \MarkupCarve\Carve\Writer\Check\Check $c
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $es
     * @param \MarkupCarve\Carve\Writer\Check\Node $owner
     * @param \MarkupCarve\Carve\Writer\Check\Cursor $at
     */
    private static function parseEndsInText(Check $c, array $es, Cursor $at, Node $owner): bool
    {
        // C2-W-125: the node before read on into this text; once its repair closes it in place, the text reads as written.
        if ($c->cut) {
            return false;
        }
        $here = $es[$at->i] ?? null;
        // C2-W-016: a CR that ends a line is read as part of the line ending, and no spelling keeps it.
        if ($here?->kind === NodeType::Text && self::endsLineWithCr($here->value ?? '', $at->vi)) {
            $c->losses[] = [$here, 'value'];

            return false;
        }
        // C2-W-093: the node before took this text into its content, its mark closing the node in place of the node's own.
        if (
            $here !== null && $at->vi === 0 && $at->i > 0 && self::startsWithCloser($es[$at->i - 1], $here)
            && self::escapeAt($c, $here, 0)
        ) {
            Check::add($c->behind, $c->last());

            return false;
        }
        // C2-W-026, C2-W-092: the content ended at the start of a line, which opened a block.
        if ($at->vi === 0 && $at->i > 0 && $es[$at->i - 1]->isBreak()) {
            self::escapeLineStart($c, $es, self::openerLine($es, $at->i), $owner);
        } elseif (isset(self::CLOSING_MARKS[$owner->type])) {
            self::closedEarly($c, $es, $at->i, $at->vi, $owner);
        } else {
            $c->losses[] = [$owner, null];
        }

        return false;
    }

    /**
     * C2-W-069: a bare emphasis or strong whose content starts or ends with its own mark, unescaped (carve#6469).
     */
    public static function markAtContentEdge(Check $c, Node $owner): bool
    {
        if (!self::isPaired($owner) || !self::hasOtherForm($c, $owner)) {
            return false;
        }
        $mark = self::CLOSING_MARKS[$owner->type];
        $first = $owner->children()[0] ?? null;
        if ($first?->kind === NodeType::Text && str_starts_with($first->value ?? '', $mark) && !self::isEscaped($c, $first, 0)) {
            return true;
        }
        $last = self::lastText($owner);

        return $last !== null && str_ends_with($last->value ?? '', $mark)
            && !self::isEscaped($c, $last, strlen($last->value ?? '') - 1);
    }

    /**
     * Whether `next` is text that starts with the closing mark of `node`.
     */
    private static function startsWithCloser(Node $node, ?Node $next): bool
    {
        $mark = self::CLOSING_MARKS[$node->type] ?? null;

        return $mark !== null && $next?->kind === NodeType::Text && str_starts_with($next->value ?? '', $mark);
    }

    /**
     * The text node `es[at.i]` is matched to its end; the parse may hold more text behind it.
     *
     * @param \MarkupCarve\Carve\Writer\Check\Check $c
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $es
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $as
     * @param \MarkupCarve\Carve\Writer\Check\Node $owner
     * @param \MarkupCarve\Carve\Writer\Check\Cursor $at
     */
    private static function afterTextNode(Check $c, array $es, array $as, Cursor $at, Node $owner): bool
    {
        $at->i++;
        $at->vi = 0;
        if ($at->aj === 0 || ($es[$at->i] ?? null)?->kind === NodeType::Text) {
            return true;
        }
        // The parse has more text here: the node after the text did not form (C2-W-093).
        if (!isset($es[$at->i])) {
            self::readOnPastEnd($c, $owner);
        } elseif (
            $at->j + 1 >= count($as) && self::isPaired($owner) && !self::joinsNext($es, $at->i)
            && !self::holdsSpelling($c, $es[$at->i], $as[$at->j], $at->aj)
        ) {
            self::closedEarly($c, $es, $at->i, 0, $owner);
        } else {
            $c->parsed = $as;
            $c->parsedAt = $at->j;

            return Respell::respell($c, $es, $at->i) && self::stepOver($c, $es, $as, $at);
        }

        return false;
    }

    /**
     * The content of `owner` read on past its end: its closing mark did not close there.
     */
    private static function readOnPastEnd(Check $c, Node $owner): void
    {
        // C2-W-069: a content mark glued to the closer could close the node, so the braced form holds it (carve#6469).
        if (self::markAtContentEdge($c, $owner)) {
            self::changeForm($c, $owner);

            return;
        }
        // C2-W-125: repair a bracketed owner's content pairing first.
        if (isset(self::BRACKETED[$owner->type]) && self::escapeInContent($c, $owner)) {
            $c->cut = true;

            return;
        }
        if (self::escapeOpeningBrace($c, $owner)) {
            Check::add($c->readOn, $c->last());
            $c->cut = true;

            return;
        }
        if (self::escapeInContent($c, $owner) || self::escapeEnd($c, self::lastText($owner), true)) {
            $c->cut = true;

            return;
        }
        // C2-W-069: a closing mark that cannot close where it stands, as behind a space, closes in the braced form.
        if (self::isPaired($owner) && self::hasOtherForm($c, $owner)) {
            self::changeForm($c, $owner);
        } else {
            $c->losses[] = [$owner, null];
        }
    }

    /**
     * C2-W-125, case one: the last brace of the content of `owner` that reads as a braced opener, with its mark behind it.
     */
    public static function escapeOpeningBrace(Check $c, Node $owner): bool
    {
        $text = self::lastText($owner);
        if ($text === null) {
            return false;
        }
        $value = $text->value ?? '';
        $closer = self::CLOSING_MARKS[$owner->type] ?? '';
        for ($at = strrpos($value, '{'); $at !== false;) {
            $next = $at + 1 < strlen($value) ? $value[$at + 1] : $closer;
            if ($next !== '' && isset(WriterTables::BRACED_NODES[$next]) && !self::isEscaped($c, $text, $at)) {
                return self::escapeAt($c, $text, $at);
            }
            if ($at === 0) {
                break;
            }
            $at = strrpos(substr($value, 0, $at), '{');
        }

        return false;
    }

    /**
     * Whether the text `a` holds the spelling of `e` from `offset` on.
     */
    private static function holdsSpelling(Check $c, Node $e, Node $a, int $offset): bool
    {
        if ($a->kind !== NodeType::Text) {
            return false;
        }
        $spelled = (string)preg_replace('/\\\\(.)/su', '$1', $c->w->spell->inlines($c->w, [$e], $c->flags));

        return substr($a->value ?? '', $offset, strlen($spelled)) === $spelled;
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Check\Check $c
     * @param \MarkupCarve\Carve\Writer\Check\Node $e
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $es
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $as
     * @param \MarkupCarve\Carve\Writer\Check\Node $owner
     * @param \MarkupCarve\Carve\Writer\Check\Cursor $at
     */
    private static function matchText(Check $c, Node $e, array $es, array $as, Cursor $at, Node $owner): bool
    {
        $a = $as[$at->j] ?? null;
        if ($a === null) {
            return self::parseEndsInText($c, $es, $at, $owner);
        }
        if ($a->kind !== NodeType::Text) {
            return self::skipConstruct($c, $e, $es, $a, $at, $owner);
        }
        if (!self::matchCharacters($c, $e, $a, $at, $es, $owner)) {
            return false;
        }

        return $at->vi < strlen($e->value ?? '') || self::afterTextNode($c, $es, $as, $at, $owner);
    }

    /**
     * The node `es[at.i]` did not form, so its markup stands in the text of the parse. Steps over it there (C2-W-091).
     *
     * @param \MarkupCarve\Carve\Writer\Check\Check $c
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $es
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $as
     * @param \MarkupCarve\Carve\Writer\Check\Cursor $at
     */
    public static function stepOver(Check $c, array $es, array $as, Cursor $at): bool
    {
        $a = $as[$at->j] ?? null;
        $spelled = $c->w->spell->inlines($c->w, [$es[$at->i]], $c->flags);
        // An escape in the node is one character of the text, so the two do not compare by length.
        if (
            $a?->kind !== NodeType::Text || str_contains($spelled, '\\')
            || substr($a->value ?? '', $at->aj, strlen($spelled)) !== $spelled
        ) {
            return false;
        }
        $at->aj += strlen($spelled);
        if ($at->aj === strlen($a->value ?? '')) {
            $at->j++;
            $at->aj = 0;
        }
        $at->i++;

        return true;
    }

    private static function isBlank(string $char): bool
    {
        return $char === ' ' || $char === "\t";
    }

    /**
     * Whether the offset `at` of `e`, the node `es[i]` of `owner`, starts a line of the written content.
     *
     * @param \MarkupCarve\Carve\Writer\Check\Node $e
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $es
     * @param \MarkupCarve\Carve\Writer\Check\Node $owner
     * @param int $at
     * @param int $i
     */
    private static function atLineStart(Node $e, array $es, int $i, int $at, Node $owner): bool
    {
        if ($at > 0) {
            return (($e->value ?? '')[$at - 1] ?? '') === "\n";
        }

        return $i > 0 ? $es[$i - 1]->isBreak() : $owner->kind === NodeType::Paragraph;
    }
}
