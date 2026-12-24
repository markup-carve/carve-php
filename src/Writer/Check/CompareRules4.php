<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Generated\WriterDelimiters as Marks;
use MarkupCarve\Carve\Generated\WriterInline as Atom;
use MarkupCarve\Carve\Generated\WriterPositions as Position;
use MarkupCarve\Carve\Json\TreeEquality;

/**
 * @internal
 */
trait CompareRules4
{
    /**
     * Where the construct `a` starts in `e`: past the blanks that start a line, except for a comment (C2-I-023).
     *
     * @param \MarkupCarve\Carve\Writer\Check\Node $e
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $es
     * @param \MarkupCarve\Carve\Writer\Check\Node $owner
     * @param \MarkupCarve\Carve\Writer\Check\Node $a
     * @param \MarkupCarve\Carve\Writer\Check\Cursor $at
     */
    private static function constructStart(Node $e, array $es, Cursor $at, Node $a, Node $owner): int
    {
        if ($a->kind === NodeType::Comment || !self::atLineStart($e, $es, $at->i, $at->vi, $owner)) {
            return $at->vi;
        }

        return $at->vi + strspn($e->value ?? '', " \t", $at->vi);
    }

    /**
     * C2-I-118: in a group past the depth cap, a bracket construct the parse read over text of the tree opens on the
     * last bracket the reader pushed. Records the opener and the end of the construct for `escapeCappedRun`.
     */
    private function recordCappedRun(Node $e, int $from, int $end, int $shift): void
    {
        $value = $e->value ?? '';
        $stop = $end < 0 ? strlen($value) : $end;
        $at = $from;
        while ($at < $stop && self::isBlank($value[$at])) {
            $at++;
        }
        $at += $shift;
        if (($value[$at] ?? '') === Atom::OPEN && ($this->c->marks[spl_object_id($e)][$at] ?? null) === true) {
            $this->c->capped[] = [$e, $at, $stop];
        }
    }

    /**
     * C2-I-118: where the escape of one capped opener is all a round asks, the escapes behind it are placed in this round.
     */
    public function escapeCappedRun(): void
    {
        $capped = $this->c->capped[0] ?? null;
        $this->c->capped = [];
        if ($capped === null || count($this->c->escapes) !== 1 || count($this->c->retracted) + count($this->c->forms) > 0) {
            return;
        }
        [$e, $opener, $stop] = $capped;
        if ($this->c->escapes[0]->node !== $e || $this->c->escapes[0]->at !== $opener) {
            return;
        }
        $value = $e->value ?? '';
        for ($at = strpos($value, Atom::OPEN, $opener + 1); $at !== false && $at < $stop; $at = strpos($value, Atom::OPEN, $at + 1)) {
            if ($this->escapeAt($e, $at)) {
                $this->c->w->shared->cappedRuns[] = [$e, $at];
            }
        }
    }

    /**
     * C2-I-089: a caret pair that a probe of note content reads, where the note's parse in its context holds none.
     */
    private function inNoteOnly(Node $a): bool
    {
        return $this->c->note !== null && ($a->kind === NodeType::FootnoteRef || $a->kind === NodeType::InlineFootnote);
    }

    /**
     * Whether the parse in its context reads a bracket construct where the note `e` is written.
     */
    public function readsBracketConstruct(Node $e): bool
    {
        $list = $this->c->parsed;
        $first = $list[$this->c->parsedAt] ?? null;
        if ($first === null) {
            return false;
        }
        $stop = ($first->start ?? 0) + self::bracketWindow($e);
        $listCount = count($list);
        for ($at = $this->c->parsedAt; $at < $listCount; $at++) {
            $node = $list[$at];
            if ($at > $this->c->parsedAt && ($node->start === null || $node->start >= $stop)) {
                break;
            }
            if (self::holdsBracketConstruct($node)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Twice the length of the text of `e` and its sigil, which bounds its written form with every character escaped.
     */
    private static function bracketWindow(Node $e): int
    {
        $total = 0;
        foreach (self::textsBelow($e) as $text) {
            $total += strlen($text->value ?? '');
        }

        return 2 * ($total + 3);
    }

    private static function holdsBracketConstruct(Node $node): bool
    {
        $pending = [$node];
        while (($below = array_pop($pending)) !== null) {
            if (isset(self::BRACKET_CONSTRUCTS[$below->type])) {
                return true;
            }
            array_push($pending, ...$below->children());
        }

        return false;
    }

    /**
     * As `readsBracketConstruct` for `es[i]`, with the window behind the text the parse read in its place.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $es
     * @param int $i
     */
    public function readsOtherBracketConstruct(array $es, int $i): bool
    {
        $list = $this->c->parsed;
        $first = $list[$this->c->parsedAt] ?? null;
        if ($first === null) {
            return false;
        }
        $stop = ($first->end ?? 0) + self::bracketWindow($es[$i]);
        $next = $i + 1;
        $listCount = count($list);
        for ($at = $this->c->parsedAt; $at < $listCount; $at++) {
            $node = $list[$at];
            if ($at > $this->c->parsedAt && ($node->start === null || $node->start >= $stop)) {
                break;
            }
            // Text of the tree can join the text around it in the parse, so only the other siblings are matched.
            while (($es[$next] ?? null)?->kind === NodeType::Text) {
                $next++;
            }
            if ($next < count($es) && self::treesEqual($es[$next], $node)) {
                $next++;
            } elseif (self::holdsBracketConstruct($node)) {
                return true;
            }
        }

        return false;
    }

    /**
     * carve-js `treesEqual` over mirror nodes.
     */
    public static function treesEqual(Node $a, Node $b): bool
    {
        return $a->print() === $b->print();
    }

    /**
     * C2-W-002, C2-A-193: the readback equality of the writer, which disregards the standard data namespaces
     * (carve-js `writerEqual`; inline extensions are compared through `TreeEquality` as the PHP readback does).
     */
    public static function writerEqual(WriterState $w, Node $expected, Node $actual): bool
    {
        if (
            self::treesEqual($expected, $actual) || self::sourceCoreEquivalent($expected, $actual)
            || (new BlankCrLines())->readBack($w, $expected, $actual)
        ) {
            return true;
        }
        // The array copy of a long group is large, so it is only built where standard data can make a difference.
        if (!self::holdsStandardData($expected)) {
            return false;
        }
        $plain = self::withoutStandardData($expected->toArray());

        return $plain !== null && TreeEquality::fingerprint($plain) === $actual->print();
    }

    /**
     * Whether a node at or below `root` holds data in a standard namespace.
     */
    private static function holdsStandardData(Node $root): bool
    {
        $pending = [$root];
        while (($node = array_pop($pending)) !== null) {
            $data = $node->field('data');
            if (is_array($data) && array_intersect_key($data, self::IGNORED_DATA) !== []) {
                return true;
            }
            foreach ($node->slotLists() as $list) {
                foreach ($list as $child) {
                    $pending[] = $child;
                }
            }
        }

        return false;
    }

    /**
     * `tree` without the standard data namespaces, or null where it holds none.
     *
     * @param array<mixed> $tree
     *
     * @return array<mixed>|null
     */
    private static function withoutStandardData(array $tree): ?array
    {
        $changed = false;
        $walk = static function (mixed $value) use (&$walk, &$changed): mixed {
            if (!is_array($value)) {
                return $value;
            }
            if (isset($value['data']) && is_array($value['data']) && array_intersect_key($value['data'], self::IGNORED_DATA) !== []) {
                $changed = true;
                $value['data'] = array_diff_key($value['data'], self::IGNORED_DATA);
                if ($value['data'] === []) {
                    unset($value['data']);
                }
            }

            return array_map($walk, $value);
        };
        $copy = $walk($tree);

        return $changed && is_array($copy) ? $copy : null;
    }

    /**
     * Whether the bare brackets of `e` in `[from, to)` close each other as ordinary brackets.
     */
    private function bracketsBalance(Node $e, int $from, int $to): bool
    {
        $value = $e->value ?? '';
        $depth = 0;
        for ($at = $from; $at < $to; $at++) {
            $char = $value[$at] ?? '';
            if (($char !== Atom::OPEN && $char !== Atom::CLOSE) || $this->isEscaped($e, $at)) {
                continue;
            }
            $depth += $char === Atom::OPEN ? 1 : -1;
            if ($depth < 0) {
                return false;
            }
        }

        return $depth === 0;
    }

    /**
     * The escapes `escapes` of a construct's opener: a case-five repair in a note, else an opener, and a read-on brace.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Escape> $escapes
     * @param \MarkupCarve\Carve\Writer\Check\Node $owner
     * @param bool $caret
     */
    private function keepOpenerEscapes(array $escapes, bool $caret, Node $owner): void
    {
        foreach ($escapes as $escape) {
            if ($caret) {
                Check::add($this->c->closers, $escape);
            } else {
                Check::add($this->c->constructs, $escape);
            }
            if (!$caret && self::readsIntoCloser($owner, $escape)) {
                Check::add($this->c->readOn, $escape);
            }
        }
    }

    /**
     * C2-W-125, case one, C2-W-088: the brace that ends the content of `owner` reads with its closing mark as a braced
     * opener, so `owner` reads on.
     */
    private static function readsIntoCloser(Node $owner, Escape $escape): bool
    {
        $value = $escape->node->value ?? '';

        return ($value[$escape->at] ?? '') === Marks::LBRACE && $escape->at === strlen($value) - 1
            && self::lastText($owner) === $escape->node && !isset(self::BRACKETED[$owner->type])
            && isset(self::CLOSING_MARKS[$owner->type]);
    }

    /**
     * The parse read a construct where the tree has text: escapes its opener and steps over it (C2-W-091).
     *
     * @param \MarkupCarve\Carve\Writer\Check\Node $e
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $es
     * @param \MarkupCarve\Carve\Writer\Check\Node $owner
     * @param \MarkupCarve\Carve\Writer\Check\Cursor $at
     * @param \MarkupCarve\Carve\Writer\Check\Node $a
     */
    private function skipConstruct(Node $e, array $es, Node $a, Cursor $at, Node $owner): bool
    {
        // C2-W-125: behind a content that ended early, the parse can open a construct on the markup of the tree.
        if ($this->c->cut) {
            return false;
        }
        $quoted = Smart::comparisonBehindQuote($es[$at->i - 2] ?? null, $es[$at->i - 1] ?? null, $e, $at->vi, $a);
        $end = $a->start === null || $a->end === null
            ? -1
            : $this->c->w->spell->spelledEnd(
                $this->c->w,
                $e,
                self::constructStart($e, $es, $at, $a, $owner),
                $a->end - $a->start,
                $this->c->flags,
            );
        $caret = $this->inNoteOnly($a);
        $before = count($this->c->escapes);
        // C2-I-089: in the note a caret pair opens nothing and its brackets are ordinary (C2-W-088).
        if ($caret && $end >= 0 && $this->bracketsBalance($e, $at->vi, $end)) {
            // nothing to escape
        } elseif ($quoted) {
            $this->escapeAt($e, $at->vi + 1);
        } else {
            $this->escapeOpener($es, $at->i, $at->vi, $a);
        }
        $this->keepOpenerEscapes(array_slice($this->c->escapes, $before), $caret, $owner);
        if ($a->start === null) {
            return false;
        }
        if (!$quoted) {
            $this->recordCappedRun($e, $at->vi, $end, self::openerShift($a));
        }
        if ($end < 0) {
            $this->c->smart()->escapeInnerQuotes($es, $at->i, $at->vi, $a);

            return false;
        }
        $at->vi = $end;
        $at->j++;
        if ($at->vi === strlen($e->value ?? '')) {
            $at->i++;
            $at->vi = 0;
        }

        return true;
    }

    /**
     * Whether the parse read `es[i]` differently because of the text beside it, which then takes a backslash.
     *
     * @param \MarkupCarve\Carve\Writer\Check\Node $e
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $es
     * @param \MarkupCarve\Carve\Writer\Check\Node $a
     * @param \MarkupCarve\Carve\Writer\Check\Node|null $after
     * @param int $i
     */
    private function readsNeighbor(Node $e, array $es, int $i, Node $a, ?Node $after): bool
    {
        $next = self::textAt($es, $i + 1);
        if (
            $next !== null && $a->field('attrs') !== null && !self::sameValue($e->field('attrs'), $a->field('attrs'))
            && str_starts_with($next->value ?? '', Marks::LBRACE)
        ) {
            return $this->escapeAt($next, 0);
        }
        // C2-I-015, C2-I-090: a backtick behind a closing run, a name character behind a mention or a tag.
        if ($next !== null && self::readsOn($e, $next, $a) && $this->differingField($e, $a) !== null) {
            if (!$this->escapeAt($next, 0)) {
                return false;
            }
            Check::add($this->c->lengthening, $this->c->last());

            return true;
        }
        if (
            $e->kind !== NodeType::SmartPunctuation || $a->kind !== NodeType::SmartPunctuation
            || ($e->field('kind') === $a->field('kind') && $e->field('source') === $a->field('source'))
        ) {
            return false;
        }

        if ($this->isDashNode($e) && $this->isDashNode($a)) {
            $this->markDashTail($es, $i, $after);
        }

        return $this->c->smart()->escapeSmartSideAfterConstruct($es, $i, $next);
    }

    /**
     * Whether the text `next` can read on into the end of the spelling of `node`: a closing backtick run, a name, or a
     * link tail or label behind a shortcut reference (C2-I-069, C2-I-072), which `read` then is no longer.
     */
    private static function readsOn(Node $node, Node $next, Node $read): bool
    {
        if ($node->field('attrs') !== null) {
            return false;
        }
        if ($node->kind === NodeType::Link || $node->kind === NodeType::Image) {
            return $node->field('refForm') === 'shortcut' && $read->field('refForm') !== 'shortcut'
                && strspn($next->value ?? '', Atom::TAIL . Atom::OPEN, 0, 1) === 1;
        }
        if ($node->kind === NodeType::Mention || $node->kind === NodeType::Tag) {
            return true;
        }

        return isset(Position::RUN_END[$node->type]) && str_starts_with($next->value ?? '', Atom::TICK);
    }

    /**
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $nodes
     * @param int $at
     */
    public static function textAt(array $nodes, int $at): ?Node
    {
        $node = $nodes[$at] ?? null;

        return $node?->kind === NodeType::Text ? $node : null;
    }

    private function isLostCode(?Node $node): bool
    {
        return $node !== null && $node->kind === NodeType::Code && $this->c->w->isLost($node);
    }

    /**
     * C2-W-125 case four. When the parse has fewer dashes, the last parsed
     * dash can include a text hyphen several nodes ahead. Record the escape
     * and let the usual comparison decide the surrounding span's form.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $es
     * @param int $i
     * @param \MarkupCarve\Carve\Writer\Check\Node|null $after
     */
    private function markDashTail(array $es, int $i, ?Node $after): void
    {
        if (!$this->isDashNode($es[$i + 1] ?? null) || $this->isDashNode($after)) {
            return;
        }
        // The next smart node will itself be compared with the last dash.
        // Its ordinary neighbor repair already sees the text in that case.
        if ($after?->kind === NodeType::SmartPunctuation && self::textAt($es, $i + 2) !== null) {
            return;
        }
        while ($this->isDashNode($es[$i] ?? null)) {
            if ($es[$i]->field('attrs') !== null) {
                return;
            }
            $i++;
        }
        $tail = self::textAt($es, $i);
        if ($this->c->stageB) {
            if ($tail?->value === Atom::HYPHEN && $this->isDashNode($es[$i + 1] ?? null)) {
                $this->c->dashRepairs[] = new Escape($tail, 0);
            }

            return;
        }
        if ($tail !== null && strspn($tail->value ?? '', Atom::HYPHEN) === 1) {
            $this->escapeAt($tail, 0);
        }
    }

    /**
     * C2-W-125 case four. Compare bytes across the run because a literal
     * hyphen can change both the width and the number of parsed dashes.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $es
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $as
     * @param \MarkupCarve\Carve\Writer\Check\Node $owner
     * @param \MarkupCarve\Carve\Writer\Check\Cursor $at
     */
    private function repairDashRun(array $es, array $as, Cursor $at, Node $owner): bool
    {
        if ($this->isDashNode($es[$at->i - 1] ?? null) && $this->isDashNode($as[$at->j - 1] ?? null)) {
            return false;
        }
        $i = $at->i;
        $width = $this->dashWidth($es, $i);
        $tail = self::textAt($es, $i);
        if ($tail === null || !str_starts_with($tail->value ?? '', Atom::HYPHEN)) {
            return false;
        }
        $j = $at->j;
        if ($this->dashWidth($as, $j, $width + 1) !== $width + 1 || $this->isDashNode($as[$j] ?? null) || !$this->escapeAt($tail, 0)) {
            return false;
        }
        // Keep the existing span choice when the first run loses several
        // nodes and the final run across the space loses just one.
        if (
            ($i - $at->i) - ($j - $at->j) > 1 && $tail->value === Atom::HYPHEN . ' '
            && self::textAt($es, $at->i - 1)?->value !== Atom::HYPHEN && $this->shorterFinalRun($es, $i + 1, $as, $j + 1)
        ) {
            return false;
        }
        // An exhausted parse can also require the enclosing span's braced form.
        $count = $i - $at->i;
        if (
            $count > 1 && $j - $at->j <= $count && !isset($as[$j])
            && self::isPaired($owner) && $this->hasOtherForm($owner)
        ) {
            $this->changeForm($owner);
        }
        $at->j = $j;
        $at->i = $i;
        if ($tail->value === Atom::HYPHEN) {
            $at->i++;
        } else {
            $at->vi = 1;
        }

        return true;
    }

    /**
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $nodes
     * @param int $limit
     * @param int $index
     */
    private function dashWidth(array $nodes, int &$index, int $limit = PHP_INT_MAX): int
    {
        $width = 0;
        while ($width < $limit && $this->isDashNode($nodes[$index] ?? null) && $nodes[$index]->field('attrs') === null) {
            $width += strlen($nodes[$index++]->string('source') ?? '');
        }

        return $width;
    }

    /**
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $expected
     * @param int $start
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $parsed
     * @param int $from
     */
    private function shorterFinalRun(array $expected, int $start, array $parsed, int $from): bool
    {
        $end = $start;
        $width = $this->dashWidth($expected, $end);
        if ($width === 0 || self::textAt($expected, $end)?->value !== Atom::HYPHEN || isset($expected[$end + 1])) {
            return false;
        }
        $stop = $from;

        return $this->dashWidth($parsed, $stop, $width + 1) === $width + 1
            && !isset($parsed[$stop]) && $end - $start === $stop - $from + 1;
    }

    private function isDashNode(?Node $node): bool
    {
        return $node?->kind === NodeType::SmartPunctuation
            && in_array($node->string('source'), [Tables::SMART_SOURCES['en_dash'], Tables::SMART_SOURCES['em_dash']], true);
    }

    /**
     * Compares an expected node that is no text with the parse. Returns false where the lists cannot be compared further.
     *
     * @param \MarkupCarve\Carve\Writer\Check\Node $e
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $es
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $as
     * @param \MarkupCarve\Carve\Writer\Check\Node $owner
     * @param \MarkupCarve\Carve\Writer\Check\Cursor $at
     */
    private function matchNode(Node $e, array $es, array $as, Cursor $at, Node $owner): bool
    {
        $a = $as[$at->j] ?? null;
        if ($a === null) {
            $this->endedEarly($es, $at->i, $owner);

            return false;
        }
        if ($a->type !== $e->type || $at->aj > 0) {
            // C2-W-125: behind a content that ended early the parse reads its neighbors otherwise.
            if ($this->c->cut) {
                return false;
            }
            $this->c->parsed = $as;
            $this->c->parsedAt = $at->j;
            $this->c->parsedOffset = $at->aj;

            return $this->c->stageB ? $this->mismatchedStageB($e, $es, $as, $at) : $this->mismatchedNode($e, $es, $as, $at);
        }
        if ($this->isLostCode($es[$at->i + 1] ?? null)) {
            // C2-W-112: the code spans behind this one were written into it and reported.
            $at->i++;
            while ($this->isLostCode($es[$at->i] ?? null)) {
                $at->i++;
            }
            $at->j++;

            return true;
        }
        if ($this->isDashNode($e) && $this->repairDashRun($es, $as, $at, $owner)) {
            return true;
        }
        if ($this->readsNeighbor($e, $es, $at->i, $a, $as[$at->j + 1] ?? null)) {
            return false;
        }
        $this->repairCommentCloser($es, $at->i, $e, $a);
        $outer = $this->c->cut;
        $asked = $this->c->changes();
        $this->c->cut = false;
        $this->c->around[] = [$es, $at->i, $this->c->flags];
        $this->compareInline($e, $a);
        array_pop($this->c->around);
        // C2-W-125: a content that read on or ended early was repaired inside; behind it the parse is read again next round.
        // A cut set inside, or before this node, holds anyway: only spell `e` when its extent decides the cut.
        $this->c->cut = $this->c->cut || $outer;
        if (!$this->c->cut && $this->c->changes() > $asked && isset(self::BRACKETED[$e->type]) && $this->extentDiffers($e, $a)) {
            $this->c->cut = true;
        }
        $at->i++;
        $at->j++;

        return isset(self::VERBATIM[$e->type]) && $this->differingField($e, $a) !== null
            ? $this->stepOverAbsorbed($e, $es, $as, $a, $at)
            : true;
    }

    /**
     * Whether the parse node `a` spans other bytes than the spelling of `e` it was read from, on one line.
     */
    private function extentDiffers(Node $e, Node $a): bool
    {
        if ($a->start === null || $a->end === null || $this->spellsLineBreak($e)) {
            return false;
        }
        $own = $this->spelling([$e]);

        return !str_contains($own, "\n") && $a->end - $a->start !== strlen($own);
    }

    /**
     * C2-W-117, C2-W-124: the span `a` read on past the spelling of `e` to a later closing run.
     *
     * @param \MarkupCarve\Carve\Writer\Check\Node $e
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $es
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $as
     * @param \MarkupCarve\Carve\Writer\Check\Cursor $at
     * @param \MarkupCarve\Carve\Writer\Check\Node $a
     */
    private function stepOverAbsorbed(Node $e, array $es, array $as, Node $a, Cursor $at): bool
    {
        if ($a->end === null || $a->start === null) {
            return true;
        }
        $own = $this->spelling([$e]);
        // Container prefixes on later lines would stand between the offsets.
        if (str_contains($own, "\n")) {
            return true;
        }
        $taken = new Taken($a->start + strlen($own), 0, '');

        return $this->loseInto($es, $as, $at, $taken, $a->end);
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Check\Node $e
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $es
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $as
     * @param \MarkupCarve\Carve\Writer\Check\Cursor $at
     */
    private function mismatchedNode(Node $e, array $es, array $as, Cursor $at): bool
    {
        if ($this->c->respell()->respell($es, $at->i)) {
            return $this->stepOver($es, $as, $at);
        }

        return $this->stepOverLost($e, $es, $as, $at);
    }

    /**
     * A node the writer reported lost is stepped over; a confirmed loss may still be followed by another node in the same parsed text.
     *
     * @param \MarkupCarve\Carve\Writer\Check\Node $e
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $es
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $as
     * @param \MarkupCarve\Carve\Writer\Check\Cursor $at
     */
    private function mismatchedStageB(Node $e, array $es, array $as, Cursor $at): bool
    {
        if ($this->c->w->isLost($e)) {
            return $this->stepOver($es, $as, $at) || $this->stepOverLost($e, $es, $as, $at);
        }
        $losses = count($this->c->losses);
        if ($this->c->respell()->respell($es, $at->i)) {
            return $this->stepOver($es, $as, $at);
        }
        if (count($this->c->losses) > $losses && $this->stepOver($es, $as, $at)) {
            return true;
        }

        return $this->stepOverLost($e, $es, $as, $at);
    }

    /**
     * C2-W-117, C2-W-124: the verbatim node `e` read back as no node of its kind, and a span of the parse that starts
     * inside its spelling reads on past it.
     *
     * @param \MarkupCarve\Carve\Writer\Check\Node $e
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $es
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $as
     * @param \MarkupCarve\Carve\Writer\Check\Cursor $at
     */
    private function stepOverLost(Node $e, array $es, array $as, Cursor $at): bool
    {
        if (!isset(self::VERBATIM[$e->type]) || $at->anchor !== $at->i) {
            return false;
        }
        $own = $this->spelling([$e]);
        if (str_contains($own, "\n") || !$this->spelledAt($at->anchorByte, $own)) {
            return false;
        }
        $offset = $at->anchorByte + strlen($own);
        $j = $at->j;
        while (isset($as[$j]) && ($as[$j]->end ?? PHP_INT_MAX) <= $offset) {
            $j++;
        }
        $reader = $as[$j] ?? null;
        $from = $reader->start ?? $offset;
        // A span that starts where `e` starts is `e` read with another closer (C2-W-112), not a span inside it.
        if ($reader === null || $from <= $at->anchorByte || $from >= $offset || !isset(self::VERBATIM[$reader->type])) {
            return false;
        }
        $at->i++;
        $at->j = $j + 1;
        $at->aj = 0;

        return $this->loseInto($es, $as, $at, new Taken($offset, 0, ''), $reader->end ?? $offset);
    }

    /**
     * Whether the written group holds `spelled` at the byte `offset`.
     */
    private function spelledAt(int $offset, string $spelled): bool
    {
        return $this->c->source !== null && $offset >= 0 && substr($this->c->source, $offset, strlen($spelled)) === $spelled;
    }

    /**
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $es
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $as
     * @param int $end
     * @param \MarkupCarve\Carve\Writer\Check\Taken $taken
     * @param \MarkupCarve\Carve\Writer\Check\Cursor $at
     */
    private function loseInto(array $es, array $as, Cursor $at, Taken $taken, int $end): bool
    {
        for (;;) {
            $this->loseBefore($es, $at, $taken, $end);
            if ($taken->offset < $end) {
                return false;
            }
            $next = self::leftoverNode($as, $at, $taken->offset);
            if ($next === null) {
                return true;
            }
            if ($next->kind === NodeType::Text) {
                $rest = substr($taken->spelled, max(0, ($next->start ?? 0) - $taken->start));

                return self::stepIntoLeftover($at, $next, $rest, $taken->offset);
            }
            $end = $next->end ?? $end;
            $at->j++;
        }
    }

    /**
     * The parse node that starts inside the leftover of the last lost node and runs on past it, or null.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $as
     * @param int $offset
     * @param \MarkupCarve\Carve\Writer\Check\Cursor $at
     */
    private static function leftoverNode(array $as, Cursor $at, int $offset): ?Node
    {
        // The parse nodes that lie inside the leftover belong to the lost node.
        while (isset($as[$at->j]) && ($as[$at->j]->end ?? PHP_INT_MAX) <= $offset) {
            $at->j++;
        }
        $from = ($as[$at->j] ?? null)?->start;

        return $from !== null && $from < $offset ? $as[$at->j] : null;
    }
}
