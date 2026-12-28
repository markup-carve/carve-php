<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Generated\WriterDelimiters as Marks;
use MarkupCarve\Carve\Generated\WriterInline as Atom;

/**
 * @internal
 */
trait CompareRules3
{
    /**
     * The backtick at `at` of the text `node` opened the code span `a`, which has no closing run: each backtick of the
     * run is escaped in turn (C2-I-017), placed in one round.
     *
     * @param \MarkupCarve\Carve\Writer\Check\Node $node
     * @param int $at
     * @param \MarkupCarve\Carve\Writer\Check\Node $a
     * @param array{array<int, int>, int}|null $index
     */
    private function escapeBackticks(Node $node, int $at, Node $a, ?array $index): void
    {
        $source = $this->c->source;
        $value = $node->value ?? '';
        $run = $at;
        while (($value[$run] ?? '') === Atom::TICK) {
            $run++;
        }
        if ($source === null) {
            return;
        }
        if ($a->start === null || $index === null) {
            $this->escapeFollowingRuns($node, $run, $run - $at);

            return;
        }
        $from = $index[0][$a->start] ?? strlen($source);
        $start = strpos($source, Atom::TICK, min($from, strlen($source)));
        if ($start === false) {
            return;
        }
        $end = $start + $run - $at;
        while ($start < $end && ($source[$start] ?? '') === Atom::TICK) {
            $start++;
        }
        if ($start !== $end || ($source[$end] ?? '') === Atom::TICK || $index[1] >= $end) {
            return;
        }
        for ($k = $at + 1; $k < $run; $k++) {
            $this->escapeAt($node, $k);
        }
    }

    /**
     * Extends the escapes of `chains` that this round places by the escapes the procedure would place behind each.
     */
    public function extendChains(): void
    {
        if ($this->c->chains === []) {
            return;
        }
        $placed = [];
        foreach ($this->c->escapes as $escape) {
            $placed[spl_object_id($escape->node)][$escape->at] = true;
        }
        $offsets = [];
        foreach ($this->c->chains as [$node, $at, $a]) {
            if (isset($placed[spl_object_id($node)][$at]) && ($node->value ?? '')[$at] === Atom::TICK && $a->start !== null) {
                $offsets[] = $a->start;
            }
        }
        $index = $this->c->source === null || $offsets === [] ? null : self::backtickIndex($this->c->source, $offsets);
        foreach ($this->c->chains as [$node, $at, $a]) {
            if (!isset($placed[spl_object_id($node)][$at])) {
                continue;
            }
            if (($node->value ?? '')[$at] === Atom::TICK) {
                $this->escapeBackticks($node, $at, $a, $index);
            } else {
                $this->escapeBrackets($node, $at, $a);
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
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $nodes
     * @param string $mark
     * @param int $from
     * @param int $start
     */
    public function escapeCloser(array $nodes, int $start, int $from, string $mark): bool
    {
        if (!$this->escapeMark($nodes, $start, $from, $mark)) {
            return false;
        }
        Check::add($this->c->closers, $this->c->last());

        return true;
    }

    /**
     * Asks for a backslash before the first bare `mark` in the text below `nodes`, from the offset `from` of the first
     * node on.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $nodes
     * @param string $mark
     * @param int $from
     * @param int $start
     */
    public function escapeMark(array $nodes, int $start, int $from, string $mark): bool
    {
        $nodesCount = count($nodes);
        for ($at = $start; $at < $nodesCount; $at++) {
            $node = $nodes[$at];
            if ($node->kind !== NodeType::Text) {
                if ($this->escapeMark($node->writtenInlines(), 0, 0, $mark)) {
                    return true;
                }

                continue;
            }
            $value = $node->value ?? '';
            $begin = $at === $start ? $from : 0;
            for ($k = $begin > strlen($value) ? false : strpos($value, $mark, $begin); $k !== false; $k = strpos($value, $mark, $k + 1)) {
                if ($this->escapeAt($node, $k)) {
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
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $es
     * @param \MarkupCarve\Carve\Writer\Check\Node $owner
     * @param int $vi
     * @param int $i
     */
    private function closedEarly(array $es, int $i, int $vi, Node $owner): void
    {
        $mark = self::CLOSING_MARKS[$owner->type] ?? null;
        if (self::isPaired($owner) && $this->hasOtherForm($owner)) {
            $this->changeForm($owner);
            // The leftover content is not a sibling. Resume at the next aligned node (C2-W-088).
            $this->c->cut = true;
        } elseif ($mark !== null && $this->escapeCloser($es, $i, $vi, $mark)) {
            $this->c->cut = true;
            if (self::isPaired($owner)) {
                $this->c->earlyClosers[] = [$owner, $this->c->last()];
            }
        } else {
            $this->c->losses[] = [$owner, null];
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
        return $node?->kind === NodeType::Text && str_starts_with($node->value ?? '', Marks::LBRACE)
            && str_ends_with($node->value ?? '', Marks::RBRACE);
    }

    /**
     * The content of `owner` ended in the parse before the expected node `es[i]`.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $es
     * @param \MarkupCarve\Carve\Writer\Check\Node $owner
     * @param int $i
     */
    private function endedEarly(array $es, int $i, Node $owner): void
    {
        $here = $es[$i] ?? null;
        // C2-W-016: a line that holds only a CR, and spaces, is a blank line once the line ending takes the CR.
        $line = $here?->isBreak() === true ? ($es[$i + 1] ?? null) : null;
        if ($line?->kind === NodeType::Text && self::endsLineWithCr($line->value ?? '', 0)) {
            $this->c->losses[] = [$line, 'value'];

            return;
        }
        // C2-W-097: a backslash at the end of the text before took the markup of this node.
        if ($i > 0 && $here?->isBreak() !== true && $this->escapeEnd(self::lastText($es[$i - 1]), false)) {
            return;
        }
        // C2-W-026, C2-W-092: the content ended at the start of a line, which opened a block.
        if ($i > 0 && $es[$i - 1]->isBreak()) {
            $this->escapeLineStart($es, self::openerLine($es, $i), $owner);
        } elseif (isset(self::CLOSING_MARKS[$owner->type])) {
            $this->closedEarly($es, $i, 0, $owner);
        } elseif ($here?->isBreak() === true && $i + 1 < count($es)) {
            $this->escapeLineStart($es, self::openerLine($es, $i + 1), $owner);
        } else {
            $this->c->losses[] = [$here ?? $owner, null];
        }
    }

    /**
     * C2-W-125, case six: the escape just placed is of the closing mark that starts the text `es[i]` behind a node.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $es
     * @param int $i
     */
    private function markLengthening(array $es, int $i): void
    {
        if ($i > 0 && self::startsWithCloser($es[$i - 1], $es[$i] ?? null)) {
            $escape = $this->c->last();
            Check::add($this->c->lengthening, $escape);
            if (self::isPaired($es[$i - 1])) {
                Check::add($this->c->pairedLengthening, $escape);
            }
        }
    }

    /**
     * Steps over the characters that the expected text `e` and the parsed text `a` share at the cursor.
     *
     * @param \MarkupCarve\Carve\Writer\Check\Node $e
     * @param \MarkupCarve\Carve\Writer\Check\Node $a
     * @param \MarkupCarve\Carve\Writer\Check\Cursor $at
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $es
     * @param \MarkupCarve\Carve\Writer\Check\Node $owner
     */
    private function matchCharacters(Node $e, Node $a, Cursor $at, array $es, Node $owner): bool
    {
        $value = $e->value ?? '';
        $other = $a->value ?? '';
        $length = min(strlen($value) - $at->vi, strlen($other) - $at->aj);
        for ($k = 0; $k < $length; $k++) {
            if ($value[$at->vi + $k] === $other[$at->aj + $k]) {
                continue;
            }
            // C2-W-125: behind a content that ended early the parse holds the rest of that content as text.
            if ($this->c->cut) {
                return false;
            }
            // C2-W-124, C2-W-091: the blanks that start a line are dropped by the parse.
            if (self::isBlank($value[$at->vi + $k]) && self::atLineStart($e, $es, $at->i, $at->vi + $k, $owner)) {
                $this->c->losses[] = [$e, 'value'];
                $at->vi += $k;
                $at->aj += $k;
                while (self::isBlank($value[$at->vi] ?? '')) {
                    $at->vi++;
                }

                return $this->matchCharacters($e, $a, $at, $es, $owner);
            }
            // The parse read a character of the text as markup, such as a backslash before punctuation (C2-W-097).
            $this->repairMismatchedCharacter($e, $other, $at, $es, $owner, $k);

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

    /**
     * The first mismatch behind the shared text prefix takes its repair.
     *
     * @param \MarkupCarve\Carve\Writer\Check\Node $e
     * @param string $other
     * @param \MarkupCarve\Carve\Writer\Check\Cursor $at
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $es
     * @param \MarkupCarve\Carve\Writer\Check\Node $owner
     * @param int $k
     */
    private function repairMismatchedCharacter(Node $e, string $other, Cursor $at, array $es, Node $owner, int $k): void
    {
        if ($this->c->stageB && $this->earlierBraceRepair($es, $at->i, $at->vi + $k)) {
            return;
        }
        if (!$this->escapeAt($e, $this->caseOneBraceAt($owner, $e, $at->vi + $k))) {
            $this->differingCharacter($e, $other, $at, $k);
        } elseif ($at->vi + $k === 0) {
            $this->markLengthening($es, $at->i);
        }
    }

    private function differingCharacter(Node $e, string $other, Cursor $at, int $k): void
    {
        if (($other[$at->aj + $k] ?? '') !== Atom::ESCAPE || !$this->escapeNoteReference($e, $at->vi + $k)) {
            $this->c->losses[] = [$e, 'value'];
        }
    }

    /**
     * C2-I-089: escapes the `[` of the earliest `[^` before `to` in `node` whose label is still open at `to`.
     */
    private function escapeNoteReference(Node $node, int $to): bool
    {
        $value = $node->value ?? '';
        $open = -1;
        for ($at = 0; $at < $to; $at++) {
            $code = $value[$at] ?? '';
            if ($code === Atom::ESCAPE) {
                $at++;
            } elseif ($code === Atom::CLOSE) {
                $open = -1;
            } elseif ($open < 0 && $code === Atom::OPEN && ($value[$at + 1] ?? '') === Atom::CARET && !$this->isEscaped($node, $at)) {
                $open = $at;
            }
        }

        return $open >= 0 && $this->escapeAt($node, $open);
    }

    /**
     * The parse ended inside the text node `es[at.i]` of `owner`.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $es
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $as
     * @param \MarkupCarve\Carve\Writer\Check\Node $owner
     * @param \MarkupCarve\Carve\Writer\Check\Cursor $at
     */
    private function parseEndsInText(array $es, array $as, Cursor $at, Node $owner): bool
    {
        // C2-W-125: the node before read on into this text; once its repair closes it in place, the text reads as written.
        if ($this->c->cut) {
            return false;
        }
        $here = $es[$at->i] ?? null;
        // C2-W-016: a CR that ends a line is read as part of the line ending, and no spelling keeps it.
        if ($here?->kind === NodeType::Text && self::endsLineWithCr($here->value ?? '', $at->vi)) {
            $this->c->losses[] = [$here, 'value'];

            return false;
        }
        // C2-W-093: the node before took this text into its content, its mark closing the node in place of the node's own.
        if (
            $here !== null && $at->vi === 0 && $at->i > 0 && self::startsWithCloser($es[$at->i - 1], $here)
            && $this->escapeAt($here, 0)
        ) {
            Check::add($this->c->behind, $this->c->last());
            $this->c->behindOwners[spl_object_id($this->c->last())] = $es[$at->i - 1];

            return false;
        }
        // C2-W-026, C2-W-092: the content ended at the start of a line, which opened a block.
        if ($at->vi === 0 && $at->i > 0 && $es[$at->i - 1]->isBreak()) {
            $this->escapeLineStart($es, self::openerLine($es, $at->i), $owner);
        } elseif (isset(self::CLOSING_MARKS[$owner->type])) {
            $this->closedEarly($es, $at->i, $at->vi, $owner);
        } else {
            $this->c->losses[] = $as === [] ? $this->emptyTitleLoss($es, $at) ?? [$owner, null] : [$owner, null];
        }

        return false;
    }

    /**
     * C2-W-124: the loss of a blank text that ends a title which reads back empty, null for any other text.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $es
     * @param \MarkupCarve\Carve\Writer\Check\Cursor $at
     *
     * @return array{\MarkupCarve\Carve\Writer\Check\Node, string|null}|null
     */
    private function emptyTitleLoss(array $es, Cursor $at): ?array
    {
        $text = $es[$at->i] ?? null;
        if (!$this->c->inTitle || $text?->kind !== NodeType::Text || trim($text->value ?? '', " \t") !== '') {
            return null;
        }
        foreach (array_slice($es, $at->i + 1) as $node) {
            if ($node->kind !== NodeType::Text || trim($node->value ?? '', " \t") !== '') {
                return null;
            }
        }

        return [$text, $text->value === '' ? null : 'value'];
    }

    /**
     * C2-W-069: a bare emphasis or strong whose content starts or ends with its own mark, unescaped (carve#6469).
     */
    public function markAtContentEdge(Node $owner): bool
    {
        if (!self::isPaired($owner) || !$this->hasOtherForm($owner)) {
            return false;
        }
        $mark = self::CLOSING_MARKS[$owner->type];
        $first = $owner->children()[0] ?? null;
        if ($first?->kind === NodeType::Text && str_starts_with($first->value ?? '', $mark) && !$this->isEscaped($first, 0)) {
            return true;
        }
        $last = self::lastText($owner);

        return $last !== null && str_ends_with($last->value ?? '', $mark)
            && !$this->isEscaped($last, strlen($last->value ?? '') - 1);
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
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $es
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $as
     * @param \MarkupCarve\Carve\Writer\Check\Node $owner
     * @param \MarkupCarve\Carve\Writer\Check\Cursor $at
     */
    private function afterTextNode(array $es, array $as, Cursor $at, Node $owner): bool
    {
        $at->i++;
        $at->vi = 0;
        if ($at->aj === 0 || ($es[$at->i] ?? null)?->kind === NodeType::Text) {
            return true;
        }
        // The parse has more text here: the node after the text did not form (C2-W-093).
        if (!isset($es[$at->i])) {
            $this->readOnPastEnd($owner);
        } elseif (
            $at->j + 1 >= count($as) && self::isPaired($owner) && !self::joinsNext($es, $at->i)
            && !$this->holdsSpelling($es[$at->i], $as[$at->j], $at->aj)
        ) {
            $this->closedEarly($es, $at->i, 0, $owner);
        } else {
            $this->c->parsed = $as;
            $this->c->parsedAt = $at->j;
            $this->c->parsedOffset = $at->aj;

            return $this->c->stageB
                ? $this->unformedStageB($es, $as, $at)
                : $this->c->respell()->respell($es, $at->i) && $this->stepOver($es, $as, $at);
        }

        return false;
    }

    /**
     * The atom behind the text did not form: a node the writer reported lost is stepped over, and the atom whose spelling
     * the parse split between text and another construct owns the loss.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $es
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $as
     * @param \MarkupCarve\Carve\Writer\Check\Cursor $at
     */
    private function unformedStageB(array $es, array $as, Cursor $at): bool
    {
        $node = $es[$at->i];
        $parsed = $as[$at->j] ?? null;
        $fragment = $parsed?->kind === NodeType::Text ? substr($parsed->value ?? '', $at->aj) : '';
        if ($this->c->w->isLost($node)) {
            return $this->stepOver($es, $as, $at);
        }
        $losses = count($this->c->losses);
        if ($this->c->respell()->respell($es, $at->i)) {
            return $this->stepOver($es, $as, $at);
        }
        if ($this->splitAtomLoss($node, $fragment)) {
            return false;
        }

        return count($this->c->losses) > $losses && $this->stepOver($es, $as, $at);
    }

    private function splitAtomLoss(Node $node, string $fragment): bool
    {
        if ($node->kind === NodeType::Text || $fragment === '') {
            return false;
        }
        $spelled = $this->c->w->spell->inlines($this->c->w, [$node], $this->c->flags);
        if (!str_starts_with($spelled, $fragment) && !str_starts_with($fragment, $spelled)) {
            return false;
        }
        $this->c->losses[] = [$node, null];

        return true;
    }

    /**
     * The content of `owner` read on past its end: its closing mark did not close there.
     */
    private function readOnPastEnd(Node $owner): void
    {
        // C2-W-069: a content mark glued to the closer could close the node, so the braced form holds it (carve#6469).
        if ($this->markAtContentEdge($owner)) {
            $this->changeForm($owner);
            // C2-W-125: the parse took the text behind the node into it, so nothing there asks this round.
            $this->c->cut = true;

            return;
        }
        // C2-W-125: repair a bracketed owner's content pairing first.
        if (isset(self::BRACKETED[$owner->type]) && $this->escapeInContent($owner)) {
            $this->c->cut = true;

            return;
        }
        if ($this->escapeOpeningBrace($owner)) {
            Check::add($this->c->readOn, $this->c->last());
            $this->c->cut = true;

            return;
        }
        if ($this->escapeInContent($owner) || $this->escapeEnd(self::lastText($owner), true)) {
            $this->c->cut = true;

            return;
        }
        // C2-W-069: a closing mark that cannot close where it stands, as behind a space, closes in the braced form.
        if (self::isPaired($owner) && $this->hasOtherForm($owner)) {
            $this->changeForm($owner);
        } else {
            $this->c->losses[] = [$owner, null];
        }
    }

    /**
     * C2-W-125, case one: the last brace of the content of `owner` that reads as a braced opener, with its mark behind it.
     */
    public function escapeOpeningBrace(Node $owner): bool
    {
        $text = self::lastText($owner);
        if ($text === null) {
            return false;
        }

        return $this->escapeStream(new BraceStream([$text], [self::CLOSING_MARKS[$owner->type] ?? '']));
    }

    /**
     * Whether the text `a` holds the spelling of `e` from `offset` on.
     */
    private function holdsSpelling(Node $e, Node $a, int $offset): bool
    {
        if ($a->kind !== NodeType::Text) {
            return false;
        }
        // C2-I-010: before any other character a backslash is text, which the parse keeps.
        $spelled = (string)preg_replace('/\\\\([\s!-\/:-@[-`{-~])/', '$1', $this->c->w->spell->inlines($this->c->w, [$e], $this->c->flags));

        return substr($a->value ?? '', $offset, strlen($spelled)) === $spelled;
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Check\Node $e
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $es
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $as
     * @param \MarkupCarve\Carve\Writer\Check\Node $owner
     * @param \MarkupCarve\Carve\Writer\Check\Cursor $at
     */
    private function matchText(Node $e, array $es, array $as, Cursor $at, Node $owner): bool
    {
        $a = $as[$at->j] ?? null;
        if ($a === null) {
            return $this->parseEndsInText($es, $as, $at, $owner);
        }
        if ($a->kind !== NodeType::Text) {
            // Blanks form no break, so they were lost in front of it (C2-W-117).
            return !($a->isBreak() && $at->vi === 0 && trim($e->value ?? '', " \t") === '')
                && $this->skipConstruct($e, $es, $a, $at, $owner);
        }
        if (!$this->matchCharacters($e, $a, $at, $es, $owner)) {
            return false;
        }

        return $at->vi < strlen($e->value ?? '') || $this->afterTextNode($es, $as, $at, $owner);
    }

    /**
     * The node `es[at.i]` did not form, so its markup stands in the text of the parse. Steps over it there (C2-W-091).
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $es
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $as
     * @param \MarkupCarve\Carve\Writer\Check\Cursor $at
     */
    public function stepOver(array $es, array $as, Cursor $at): bool
    {
        $a = $as[$at->j] ?? null;
        $spelled = $this->c->w->spell->inlines($this->c->w, [$es[$at->i]], $this->c->flags);
        // An escape in the node is one character of the text, so the two do not compare by length.
        if (
            $a?->kind !== NodeType::Text || str_contains($spelled, Atom::ESCAPE)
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
