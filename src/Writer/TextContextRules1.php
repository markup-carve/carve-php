<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use Closure;
use MarkupCarve\Carve\Generated\WriterBlocks as Shape;
use MarkupCarve\Carve\Generated\WriterDelimiters as Marks;
use MarkupCarve\Carve\Generated\WriterInline as Atom;
use MarkupCarve\Carve\Generated\WriterPositions as Position;
use MarkupCarve\Carve\Inline\Chars;

/**
 * @phpstan-import-type WriteState from \MarkupCarve\Carve\Writer\Text
 * @internal
 */
trait TextContextRules1
{
    /**
     * Starts the record of a top-level block group; returns the record of the groups before it.
     */
    public function enterGroup(): bool
    {
        $outer = $this->undecided;
        $this->undecided = false;

        return $outer;
    }

    /**
     * Ends the record of a top-level block group: whether it left an escape undecided. The record of all groups
     * goes on.
     */
    public function leaveGroup(bool $outer): bool
    {
        $group = $this->undecided;
        $this->undecided = $outer || $group;

        return $group;
    }

    /**
     * Starts the record of a table's cell backticks; returns the record of the tables before it.
     */
    public function enterTable(): bool
    {
        $outer = $this->cellTicks;
        $this->cellTicks = false;

        return $outer;
    }

    /**
     * Ends the record of a table: whether it left a cell backtick to the rounds. The record of all tables goes on.
     */
    public function leaveTable(bool $outer): bool
    {
        $table = $this->cellTicks;
        $this->cellTicks = $outer || $table;

        return $table;
    }

    /**
     * Capture one local write's cap signal without letting a nested write replace its caller's signal.
     *
     * @template T
     *
     * @param \Closure(): T $write
     *
     * @return array{T, bool}
     */
    public function captureDepthCap(Closure $write): array
    {
        $outer = $this->depthCapSeen;
        $this->depthCapSeen = false;
        try {
            $result = $write();

            return [$result, $this->depthCapSeen];
        } finally {
            $this->depthCapSeen = $outer;
        }
    }

    /**
     * The public state a write reads and sets, for `WriteMemo`.
     *
     * @return WriteState
     */
    public function writeState(): array
    {
        return [
            $this->recorded, $this->recordedDecided, $this->recordedPairs, $this->captionTexts, $this->recordedOwn,
            $this->tickKindRounds, $this->undecided, $this->caseFive, $this->gluedElsewhere, $this->closesFence,
            $this->cellTicks, $this->cellKinds, $this->conservative, $this->suppliedTree, $this->bareSigils,
            $this->recordedSpelling, $this->unrecorded,
        ];
    }

    /**
     * @phpstan-param WriteState $state
     *
     * @param array<mixed> $state `writeState()`.
     */
    public function restoreWriteState(array $state): void
    {
        [
            $this->recorded, $this->recordedDecided, $this->recordedPairs, $this->captionTexts, $this->recordedOwn,
            $this->tickKindRounds, $this->undecided, $this->caseFive, $this->gluedElsewhere, $this->closesFence,
            $this->cellTicks, $this->cellKinds, $this->conservative, $this->suppliedTree, $this->bareSigils,
            $this->recordedSpelling, $this->unrecorded,
        ] = $state;
    }

    /**
     * `$recordedSpelling`, null where the records do not hold every backslash of the write.
     *
     * @return array<string, array<int, true>>|null
     */
    public function spelling(): ?array
    {
        return $this->unrecorded ? null : $this->recordedSpelling;
    }

    /**
     * @param string $value
     * @param \MarkupCarve\Carve\Writer\Context $c Context at the start of the text; the text is followed by `$next`.
     * @param int $next First character written after the text, 10 at a line end, -1 at the end of the content.
     *
     * @return string
     */
    public function escape(string $value, Context $c, int $next): string
    {
        if ($c->writerState?->repairTrace !== null) {
            $escaped = [];
            $trace = $c->writerState->repairTrace;
            $out = $trace->bareText($value, $c->textPath, $next, $c->fragmentFrom, $c->inCell, $c->pairEscapes, $escaped);
            $c->escapedAt = $escaped;

            return $out;
        }

        return $this->escapeText($value, $c, $next);
    }

    private function escapeText(string $value, Context $c, int $next): string
    {
        $out = $this->escapedText($value, $c, $next);
        if ($this->recorded !== null) {
            // A path without escapes is left out: its seed is empty, and a long paragraph has one per text node
            // (carve-php#5722).
            $escaped = array_filter($c->escapedAt);
            $decided = array_diff_key($escaped, $c->gluedBraces);
            $own = $c->ownAt;
            $this->recordSpelling($value, $c, $next, $escaped);
            if ($c->fragmentFrom > 0) {
                // A later fragment of a continued cell adds its escapes, at their offsets in the text node.
                $escaped = ($this->recorded[$c->textPath] ?? []) + Text::shifted($escaped, $c->fragmentFrom);
                $decided = ($this->recordedDecided[$c->textPath] ?? []) + Text::shifted($decided, $c->fragmentFrom);
                $own = ($this->recordedOwn[$c->textPath] ?? []) + Text::shifted($own, $c->fragmentFrom);
            }
            unset($this->recordedDecided[$c->textPath], $this->recordedOwn[$c->textPath]);
            if ($own !== []) {
                $this->recordedOwn[$c->textPath] = $own;
            }
            if ($escaped === []) {
                unset($this->recorded[$c->textPath]);
            } else {
                $this->recorded[$c->textPath] = $escaped;
                if ($decided !== []) {
                    $this->recordedDecided[$c->textPath] = $decided;
                }
            }
        }

        return $out;
    }

    /**
     * @param string $value
     * @param \MarkupCarve\Carve\Writer\Context $c
     * @param int $next
     * @param array<int, bool> $escaped
     */
    private function recordSpelling(string $value, Context $c, int $next, array $escaped): void
    {
        unset($this->recordedSpelling[$c->textPath]);
        if ($c->fragmentFrom > 0) {
            // The fragments of a continued cell are written apart, each with its own last character.
            $this->unrecorded = true;

            return;
        }
        if ($escaped === [] && !str_contains($value, Atom::ESCAPE)) {
            return;
        }
        $spelling = RepairTrace::ownSpelling($value, $next, $c->inCell);
        if ($spelling === []) {
            return;
        }
        $this->recordedSpelling[$c->textPath] = $spelling;
        $this->unrecorded = $this->unrecorded || array_diff_key($spelling, $escaped) !== [];
    }

    private function escapedText(string $value, Context $c, int $next): string
    {
        $n = strlen($value);
        $c->escapeKinds = [];
        $c->ownAt = [];
        if (Text::unchangedText($value, $c)) {
            // The escapes of the text before must not stand for this one in the record (C2-W-091).
            $c->escapedAt = [];

            return $value;
        }
        $marks = $this->lineStartMark($value, $c, $next);
        $ownedLineStart = $this->ownedLineStart($value, $marks, $c);
        $c->escapedAt = [];
        $c->gluedBraces = [];
        $out = '';
        $prev = $c->last;
        [$balanced, $ticks, $lineOpener] = $this->loopFacts($value, $marks, $c, $next);
        $liveTicks = [];
        $lineEnd = strpos($value, "\n");
        $lineEnd = $lineEnd === false ? $n : $lineEnd;
        for ($i = 0; $i < $n; $i++) {
            if ($i > $lineEnd) {
                $nextLine = strpos($value, "\n", $i);
                $lineEnd = $nextLine === false ? $n : $nextLine;
            }
            $ch = $value[$i];
            $byte = ord($ch);
            if ($byte >= 0x80) {
                $len = Chars::len($value, $i);
                $out .= substr($value, $i, $len);
                $prev = Chars::at($value, $i);
                $i += $len - 1;

                continue;
            }
            $punctuation = str_contains(self::PUNCT, $ch);
            if (
                $i > 0 && $i !== $marks && !$punctuation
                && !isset($c->pairEscapes[$i]) && !isset($c->behindMarker[$i])
            ) {
                $c->gluedBrace = false;
                $run = $this->plainRun($value, $i, $marks, $c);
                $out .= substr($value, $i, $run);
                $prev = ord($value[$i + $run - 1]);
                $i += $run - 1;

                continue;
            }
            $after = Text::afterByte($value, $i, $n, $next);
            if ($byte === Atom::COLON_CODE && Text::copyInnerColons($value, $i, $prev, $marks, $lineOpener, $c, $out)) {
                continue;
            }
            $own = ($i === $c->escapeFollowingPipeAt && $ch === Shape::PIPE) || isset($c->pairEscapes[$i]) || isset($c->behindMarker[$i])
                || isset($liveTicks[$i]) || ($i === 0 && $ownedLineStart)
                || ($ch === Atom::TAG && $this->captionTexts !== null && $this->captionMark($c, $after));
            $c->gluedBrace = false;
            $repair = !$own && (($i === 0 && Text::atomRunGoesOn($value, $c, $next)) || $i === $marks
                || ($punctuation
                && !($ch === Atom::TICK && $ticks !== null && !isset($ticks[$i]))
                && !($c->inBracket && isset($balanced[$i])) && $this->needs($value, $i, $prev, $after, $c, $next)));
            $escape = $own || $repair;
            // C2-W-095: a text quote takes its backslash in every form: bare, it always reads as smart punctuation, so
            // the first round escapes every one.
            if (($own && !isset($c->pairEscapes[$i])) || ($escape && isset(Atom::QUOTE_MARKS[$ch]))) {
                $c->ownAt[$i] = true;
            }
            // C2-W-094: a bracket in the text of a bracketed node pairs with nothing outside it, so its escape is no
            // kind for the leaf.
            // C2-W-088: nor is the escape of a mark that would close its node early (C2-W-125, case five).
            if (
                $repair && !str_contains(self::ALWAYS, $ch) && !($ch === Atom::OPEN && $c->inBracket && $i !== $marks)
                && !Text::closesOpenMark($ch, $after, $c) && !Text::gluedBrace($c)
            ) {
                $c->escapeKinds[$i] = Text::kindOf($value, $i, $i === $marks, $after);
            } elseif (!$escape && $c->kinds !== [] && $punctuation) {
                $escape = Text::potential($value, $i, $prev, $after, $c, $lineOpener);
            }
            // A brace that starts a line is left to the line rules, where a block attribute line may form.
            if (!$escape && $byte === Marks::LBRACE_CODE && Text::copyLiteralBlock($value, $i, $lineEnd, $c, $out, $prev)) {
                continue;
            }
            if ($escape) {
                $this->recordSpecialEscape($value, $i, $marks, $byte, $c, $liveTicks);
            }
            $c->escapedAt[$i] = $escape;
            $out .= $escape ? '\\' . $ch : $ch;
            $prev = $byte;
        }

        return $out;
    }

    private function ownedLineStart(string $value, int $marks, Context $c): bool
    {
        if ($c->caretLine) {
            return true;
        }
        if ($marks !== 0) {
            return false;
        }

        return ($value[0] === Marks::LBRACE && Text::attributeLinesBeforeComment($c))
            || ($value[0] === Atom::OPEN && $c->owner === 'top' && $this->definitionTitleLine($c->openedLine ?? $value));
    }

    private function plainRun(string $value, int $i, int $marks, Context $c): int
    {
        $run = $c->pairEscapes === [] && $c->behindMarker === []
            ? max(1, strspn($value, 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789 ', $i)) : 1;
        if ($marks > $i && $marks < $i + $run) {
            $run = $marks - $i;
        }
        for ($at = $i; $at < $i + $run; $at++) {
            $c->escapedAt[$at] = false;
        }

        return $run;
    }

    /**
     * @param string $value
     * @param int $i
     * @param int $marks
     * @param int $byte
     * @param \MarkupCarve\Carve\Writer\Context $c
     * @param array<int, true> $liveTicks
     */
    private function recordSpecialEscape(string $value, int $i, int $marks, int $byte, Context $c, array &$liveTicks): void
    {
        if ($byte === Marks::LBRACE_CODE) {
            $liveTicks += Text::liveTicks($value, $i, $c);
        }
        if (Text::gluedBrace($c)) {
            $c->gluedBraces[$i] = true;
            if (!$c->gluedNode && $this->recorded !== null) {
                $this->gluedElsewhere = true;
            }
        }
        if ($i === 0 && $marks === 0 && $byte === 0x3A && $this->recorded !== null && Text::closerLine($c)) {
            $this->closesFence = true;
        }
    }

    /**
     * What the escape loop reads of the context, which the loop does not change: the balanced brackets of the text, the
     * backticks that take a backslash, and the line opener a reported line kind escapes. Sets the local pair partners.
     *
     * @param string $value
     * @param int $marks
     * @param \MarkupCarve\Carve\Writer\Context $c
     * @param int $next
     *
     * @return array{array<int, mixed>, array<int, true>|null, int}
     */
    private function loopFacts(string $value, int $marks, Context $c, int $next): array
    {
        $c->localPartners = $c->here < 0 ? $this->siblingPartners($value, $c) : null;

        return [
            $c->inBracket ? ($c->bracketPairs[$c->textPath] ?? []) : [],
            $c->inCell && str_contains($value, Atom::TICK) ? $this->cellTicks($value, $c) : $this->tickEscapes($value, $c, $next, $marks),
            $marks < 0 && $c->lineStart && $c->kinds !== [] ? Text::lineOpenerAt($value, $c) : -1,
        ];
    }

    /**
     * The cell backticks are left to the read-back, bare or with the backslashes of their kind where the row pairs a run
     * of the cell across a pipe; the conservative form escapes every one (C2-W-088).
     *
     * @param string $value
     * @param \MarkupCarve\Carve\Writer\Context $c
     *
     * @return array<int, true>|null
     */
    private function cellTicks(string $value, Context $c): ?array
    {
        if ($this->conservative) {
            return null;
        }
        $this->undecided = true;
        $this->cellTicks = true;
        if (!$c->cellKind) {
            return [];
        }
        $this->cellKinds = true;
        $offsets = [];
        for ($at = strpos($value, Atom::TICK); $at !== false; $at = strpos($value, Atom::TICK, $at + 1)) {
            if ($at === 0 || $value[$at - 1] !== Atom::TICK) {
                $offsets[$at] = true;
            }
        }

        return $offsets;
    }

    /**
     * Bare text runs with different lengths do not close each other. Plan escapes from right to left so an escaped
     * prefix cannot make an earlier run acquire a closer (C2-W-088, C2-W-091).
     *
     * @param string $value
     * @param \MarkupCarve\Carve\Writer\Context $c
     * @param int $next The character after the text.
     * @param int $marks The offset the line start escapes, or -1.
     *
     * @return array<int, true>|null Null escapes every backtick.
     */
    private function tickEscapes(string $value, Context $c, int $next, int $marks): ?array
    {
        if (!str_contains($value, Atom::TICK)) {
            return null;
        }
        if ($this->leafTickPlan($c) !== null) {
            return $this->plannedTicks($c, $marks);
        }
        $runs = [];
        preg_match_all('/`+/', $value, $matches, PREG_OFFSET_CAPTURE);
        foreach ($matches[0] as [$run, $at]) {
            $runs[] = [$at, strlen($run)];
        }
        $lead = Text::leadTick($value, $c, $marks);
        if (count($runs) < 2) {
            return $this->singleRunEscapes($value, $runs[0], $c, $next, $lead);
        }
        $c->neighborTick ??= $this->hasNeighborTick($c);
        if ($c->neighborTick) {
            return null;
        }

        $firsts = $c->tickReportedOnly ? [] : array_column($runs, 0);

        $end = strlen($value);

        return $this->tickRounds(
            [...$runs, ...$this->verbatimRunsBehind($value, $c)],
            $firsts,
            $lead >= 0 ? [$lead => true] : [],
            fn (int $at): bool => $at >= $end,
        );
    }

    /**
     * The backticks of the text by its leaf's plan. A tick the line start of this text escapes stops a pair the plan
     * read across it, so the plan is made again with it.
     *
     * @param \MarkupCarve\Carve\Writer\Context $c
     * @param int $marks
     *
     * @return array<int, true>
     */
    private function plannedTicks(Context $c, int $marks): array
    {
        $forced = $c->tickForced;
        foreach ([$marks, ...array_keys($c->behindMarker)] as $at) {
            $global = $c->tickAt[$c->textPath][$at] ?? null;
            if ($global !== null) {
                $forced[$global] = true;
            }
        }
        if ($forced !== $c->tickForced) {
            $c->tickForced = $forced;
            $c->tickPlan = null;
        }

        return $this->leafTickPlan($c)[$c->textPath] ?? [];
    }

    /**
     * C2-W-088: the rounds of the backtick kind. Each code span the runs open reports its opener; the first report
     * also escapes every potential opener of the kind, `$firsts`, none where only the reported openers are escaped. A
     * rest that still opens a span is reported in a later round.
     *
     * @param array<array{int, int}> $runs
     * @param array<int> $firsts
     * @param array<int, true> $escaped
     * @param \Closure(int): bool|null $fixed Whether the tick at an offset is a verbatim node's, which takes no escape.
     * @param array<int, true> $shielded
     *
     * @return array<int, true>
     */
    private function tickRounds(array $runs, array $firsts, array $escaped, ?Closure $fixed = null, array $shielded = []): array
    {
        $kind = $firsts === [];
        while (($open = Text::spanOpeners($runs, $escaped, $fixed, $shielded)) !== []) {
            if (!$kind) {
                $kind = true;
                $escaped += array_fill_keys($firsts, true);
                $this->tickKindRounds++;
            }
            $escaped += array_fill_keys($open, true);
        }

        return $escaped;
    }

    /**
     * Whether the leaf of `$c` has a backtick plan, which the bracketed content inside it then reads too.
     *
     * @param \MarkupCarve\Carve\Writer\Context $c
     *
     * @return bool
     */
    public function hasTickPlan(Context $c): bool
    {
        return $this->leafTickPlan($c) !== null;
    }

    /**
     * C2-W-088: the backticks that take a backslash in each text of a leaf whose backticks stand only in text, in
     * paired and braced spans included, so a code span can pair runs of different texts. Null for another leaf.
     *
     * @param \MarkupCarve\Carve\Writer\Context $c
     *
     * @return array<string, array<int, true>>|null
     */
    private function leafTickPlan(Context $c): ?array
    {
        if ($c->tickPlan !== null) {
            return $c->tickPlan === false ? null : $c->tickPlan;
        }
        $c->tickPlan = false;
        $c->tickAt = [];
        $flat = '';
        $owners = [];
        $shielded = [];
        $atoms = [];
        $tails = [];
        if (
            $c->leafNodes === null || !$this->read->valuesHold($c->leafNodes, Atom::TICK)
            || !$this->planNodes($c->leafNodes, $c->leafPath, $flat, $owners, true, $shielded, $atoms, $tails) || $owners === []
        ) {
            return null;
        }
        foreach ($owners as $at => [$path, $offset]) {
            $c->tickAt[$path][$offset] = $at;
        }
        $inventory = new TickRunInventory($flat, $owners, $c->tickForced);
        if (!$inventory->scan()) {
            return null;
        }
        $runs = $inventory->runs;
        $firsts = $inventory->firsts;
        $escaped = $inventory->escaped;
        // C2-W-088: where the bare text pairs the runs otherwise than the verbatim nodes, its parse holds a code span
        // the tree does not, which reports the kind: every first tick of a text run takes the backslash.
        if (
            $inventory->gluedSeen && !$inventory->prefixGluedSeen && !$c->tickReportedOnly
            && Text::barePairsOtherwise($flat, $atoms, $shielded)
        ) {
            $escaped += array_fill_keys($firsts, true);
            $this->tickKindRounds++;
        }
        if (!$c->inLineBlock) {
            $escaped += Text::fenceLineTicks($flat, $owners);
        }
        $linkTicks = new LinkTickPlan($c, $runs, $owners);
        $lineEscape = $linkTicks->lineEscape();
        if ($lineEscape !== null) {
            $escaped[$lineEscape] = true;
        }
        $plan = [];
        $fixed = fn (int $at): bool => !isset($owners[$at]);
        $firsts = $c->tickReportedOnly || $linkTicks->reportedOnly() ? [] : $firsts;
        foreach (array_keys($this->tickRounds($runs, $firsts, $escaped, $fixed, $shielded + $tails)) as $at) {
            if (!isset($owners[$at])) {
                continue;
            }
            [$path, $offset] = $owners[$at];
            $plan[$path][$offset] = true;
        }
        $c->tickShielded = $this->unshielded($shielded, $owners, [$runs, $firsts, $escaped, $fixed, $tails]);
        $c->tickPlan = $plan;

        return $plan;
    }

    /**
     * Where the writer escapes the brace of a literal block, its backticks take the plan without the shield.
     *
     * @param array<int, true> $shielded
     * @param array<int, array{string, int}> $owners
     * @param array{array<array{int, int}>, array<int>, array<int, true>, \Closure(int): bool, array<int, true>} $rounds The
     *   arguments of the plan's rounds.
     *
     * @return array<string, array<int, true>>
     */
    private function unshielded(array $shielded, array $owners, array $rounds): array
    {
        if ($shielded === []) {
            return [];
        }
        $bare = $this->tickRounds(...$rounds);
        $out = [];
        foreach (array_keys($shielded) as $at) {
            if (isset($bare[$at], $owners[$at])) {
                [$path, $offset] = $owners[$at];
                $out[$path][$offset] = true;
            }
        }

        return $out;
    }

    /**
     * C2-W-146: the text `$value` written with the backslashes the pair rules of lint ask for on its spelling, each
     * mark of a reported opening run escaped, until they ask for none. `$c` is the context before the text.
     *
     * @param string $value
     * @param \MarkupCarve\Carve\Writer\Context $c
     * @param int $next
     * @param string|null $pairBefore The preceding inline node's pair boundary, when known.
     *
     * @return string
     */
    public function escapePairs(string $value, Context $c, int $next, ?string $pairBefore = null): string
    {
        // A traced write spells a caption bare too: Stage B adds its pair escapes after the verify (C2-W-088, C2-W-146).
        if ($c->inRuby || $c->writerState?->repairTrace !== null) {
            $c->pairEscapes = $c->labelEscapes;
            $out = $this->escape($value, $c, $next);
            $c->pairEscapes = [];

            return $out;
        }
        if (
            $c->labelEscapes === [] && ($c->runPairEscapes[$c->textPath] ?? []) === []
            && Text::unchangedText($value, $c)
        ) {
            $c->pairEscapes = [];
            $out = $this->escape($value, $c, $next);
            $c->pairEscapes = [];
            if ($this->recorded !== null) {
                unset($this->recordedPairs[$c->textPath]);
            }

            return $out;
        }
        // Escaping adds only backslashes, so a value without a pair mark asks for no round and needs no copy of `$c`.
        $start = strpbrk($value, Position::PAIR_STARTS) === false ? null : clone $c;
        $forced = ($c->runPairEscapes[$c->textPath] ?? []) + $c->labelEscapes;
        $before = $this->pairBefore($c, $pairBefore);
        $after = $this->asciiBoundary($next);
        $c->pairEscapes = $forced;
        $out = $this->escape($value, $c, $next);
        $c->pairEscapes = [];
        for ($round = 0; $start !== null && $round < 64; $round++) {
            $asked = Text::pairOpeners($out, $c->escapedAt, $value, -1, $before, $after);
            $asked = array_diff_key($asked, $forced);
            if ($asked === []) {
                break;
            }
            if ($round === 0) {
                $asked = Text::settledPairEscapes($value, $c->escapedAt, $forced, $asked, $round, $before, $after);
            }
            $forced += $asked;
            $again = clone $start;
            $again->pairEscapes = $forced;
            // The first write charged the reparse of its first line; the same line again is no new repair state.
            $again->writerState = null;
            $out = $this->escape($value, $again, $next);
            foreach (get_object_vars($again) as $name => $field) {
                $c->{$name} = $field;
            }
            $c->pairEscapes = [];
            $c->writerState = $start->writerState;
        }
        if ($this->recorded !== null) {
            $pairs = array_intersect_key($this->recorded[$c->textPath] ?? [], array_diff_key($forced, $c->labelEscapes));
            if ($pairs === []) {
                unset($this->recordedPairs[$c->textPath]);
            } else {
                $this->recordedPairs[$c->textPath] = $pairs;
            }
        }

        return $out;
    }

    private function pairBefore(Context $c, ?string $boundary): string
    {
        return $boundary ?? $this->asciiBoundary($c->last);
    }
}
