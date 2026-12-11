<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Writer\RoundTrace;

/**
 * C2-W-088 Stage B (carve#6579): one bare comparison, one complete candidate with the C2-W-125 table rows, one verify
 * parse and one reported-openers fallback, a port of carve-js write-repair-stageb.ts `repairGroupStageB`.
 *
 * @internal
 */
trait PassesStageB
{
    /**
     * C2-W-088: a group's bare source supplied by the outer writer is already its first candidate. When that group's
     * read-back holds, only C2-W-146 caret and pair escapes remain. Place caret escapes from read-back text positions
     * together; a pair, uncertain position or failed verification takes the ordinary Stage B pass.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param bool $first
     * @param string $bare
     */
    public function settleBareGroup(array $group, string $bare, bool $first): bool
    {
        if (RoundTrace::$hook !== null || $bare === '') {
            return false;
        }
        $w = $this->w;
        $chars = $w->shared->chars;
        $rewritten = $w->shared->rewritten;
        $w->group = $group;
        $source = ($first ? '' : "\n") . $bare . "\n";
        $w->shared->rewritten += strlen($source);
        $read = Compare::parseChunk($w, $source);
        $settled = $w->roundState()->groupEqual($group, $read->children());
        if ($settled && !$w->exhausted() && $w->pairEscapes($group) === []) {
            $caret = $this->missingCaretEscapes($group);
            $candidate = $this->bareCaretCandidate($read->children(), $caret, $source);
            if ($candidate !== null) {
                $w->shared->rewritten += strlen($candidate) - strlen($source);
                $w->parsed = $candidate === $source ? $read : Compare::parseChunk($w, $candidate);
                if (!$w->exhausted() && $w->roundState()->groupEqual($group, $w->parsed->children())) {
                    $body = substr($candidate, $first ? 0 : 1, -1);
                    $w->lines = explode("\n", $body);
                    $w->roundState()->addEscapes($caret);

                    return true;
                }
            }
        }
        $w->shared->chars = $chars;
        $w->shared->rewritten = $rewritten;
        $w->parsed = null;

        return false;
    }

    /**
     * Insert the carets by the positions of their equal read-back text nodes. The mirror paths identify only the
     * requested nodes, so this does not materialize every descendant of a large group.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $read
     * @param list<\MarkupCarve\Carve\Writer\Check\Escape> $caret
     * @param string $source
     */
    private function bareCaretCandidate(array $read, array $caret, string $source): ?string
    {
        if ($caret === []) {
            return $source;
        }
        $places = [];
        foreach ($caret as $escape) {
            if ($escape->at !== 0 || preg_match('~^/children/(\d+)((?:/children/\d+)*)$~', $escape->node->path, $match) !== 1) {
                return null;
            }
            $block = (int)$match[1] - $this->w->groupFirst;
            $actual = $read[$block] ?? null;
            if ($actual === null) {
                return null;
            }
            $steps = explode('/', trim($match[2], '/'));
            $stepCount = count($steps);
            for ($step = 0; $step + 1 < $stepCount; $step += 2) {
                if ($steps[$step] !== 'children') {
                    return null;
                }
                $actual = $actual->children()[(int)$steps[$step + 1]] ?? null;
                if ($actual === null) {
                    return null;
                }
            }
            $start = $actual->start;
            if (
                $actual->kind !== NodeType::Text || $actual->value !== $escape->node->value || $start === null
                || ($source[$start] ?? null) !== '^' || ($start > 0 && $source[$start - 1] === '\\')
            ) {
                return null;
            }
            $places[$start] = true;
        }

        return count($places) === count($caret) ? $this->insertCaretEscapes($source, $places) : null;
    }

    /**
     * @param string $source
     * @param array<int, true> $places
     */
    private function insertCaretEscapes(string $source, array $places): string
    {
        ksort($places, SORT_NUMERIC);
        $candidate = '';
        $from = 0;
        foreach ($places as $at => $_) {
            $candidate .= substr($source, $from, $at - $from) . '\\';
            $from = $at;
        }

        return $candidate . substr($source, $from);
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Check\Node $document
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param bool $first
     */
    public function repairGroupStageB(Node $document, array $group, bool $first): void
    {
        $w = $this->w;
        $lossStart = count($w->lossLog);
        $this->dropLinkFallback();
        $w->linkFallback = false;
        $w->kindRounds = true;
        $this->rewrite($group);
        if ($w->lines === [] || !$this->withinBudget($group)) {
            return;
        }
        $unformed = $this->stageBCompare($document, $group, $first);
        $bare = $this->bareWithForms($document, $group, $first, $unformed);
        if ($bare === null) {
            return;
        }
        if ($bare->readsBack) {
            $this->finishStageBLint($group, $first);

            return;
        }
        // C2-W-005: when line one alone changes the block and the bare comparison asks for no escape or alternate form,
        // the candidate starts below one blank line.
        if ($first && $this->stageBInitialBlank($bare, $group, $lossStart)) {
            $w->blankFirst = true;
        }
        // The fallback needs neither the bare tree nor more than the bare losses, and a long group would hold that tree
        // through the verify parse.
        $parsed = $w->parsed;
        $w->parsed = null;
        $original = $this->save();
        $w->parsed = $parsed;
        unset($parsed);
        $choices = $this->stageBBareChoices($bare, $group);
        $bareLosses = $bare->losses;
        unset($bare, $unformed);
        $w->parsed = null;
        $this->rewrite($group);
        if (!$this->withinBudget($group)) {
            return;
        }
        $lead = $first && !$w->blankFirst;
        $verified = $this->stageBCompare($document, $group, $lead);
        if ($verified->readsBack) {
            $this->finishStageBLint($group, $lead);

            return;
        }
        $this->stageBFallback($document, $bareLosses, $verified, $original, $group, $first, $lossStart, $choices);
    }

    /**
     * Writes the group again with the escapes and forms of the state and charges the written bytes (C2-W-133).
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     */
    private function rewrite(array $group): void
    {
        $this->resetLines();
        $this->w->writeGroup($group);
        foreach ($this->w->lines as $line) {
            $this->w->shared->rewritten += strlen($line) + 1;
        }
    }

    /**
     * C2-W-133 counts every group parse against the one document repair budget.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     */
    private function withinBudget(array $group): bool
    {
        if (!$this->w->exhausted()) {
            return true;
        }
        $this->w->refuse($group[0]);

        return false;
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Check\Node $document
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param bool $first
     * @param \MarkupCarve\Carve\Writer\Check\Node|null $parsed
     * @param bool $rescueRound
     */
    private function stageBCompare(Node $document, array $group, bool $first, ?Node $parsed = null, bool $rescueRound = false): Check
    {
        return Compare::compareGroup($this->w, $document, $group, $this->stageBSource($first), $first, true, $parsed, $rescueRound);
    }

    private function stageBSource(bool $first): string
    {
        return ($first ? '' : "\n") . implode("\n", $this->w->lines) . "\n";
    }

    /**
     * Whether the written group reads back as its blocks; the parse stays the writer's current one.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param bool $first
     */
    private function stageBReadsBack(array $group, bool $first): bool
    {
        $this->w->parsed = Compare::parseChunk($this->w, $this->stageBSource($first));

        return $this->w->roundState()->groupEqual($group, $this->w->parsed->children());
    }

    /**
     * C2-W-069, C2-W-088: the bare text carries the braced forms its own parse asks for, so the kinds come from the
     * parse of that text (carve#7900). A form is kept only where that parse reads back or still reports a kind or a
     * form. Null when refused.
     *
     * @param \MarkupCarve\Carve\Writer\Check\Node $document
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param bool $first
     * @param \MarkupCarve\Carve\Writer\Check\Check $bare
     */
    private function bareWithForms(Node $document, array $group, bool $first, Check $bare): ?Check
    {
        if ($bare->readsBack || $bare->forms === []) {
            return $bare;
        }
        $unformed = $this->save();
        foreach ($bare->forms as $node) {
            if (!$bare->compare()->repairedBracketBelow($node)) {
                $this->w->roundState()->setForm($node);
            }
        }
        $this->rewrite($group);
        if (!$this->withinBudget($group)) {
            return null;
        }
        $formed = $this->stageBCompare($document, $group, $first);
        if ($formed->readsBack || $formed->constructs !== [] || $formed->forms !== []) {
            return $formed;
        }
        $this->restore($unformed);
        $this->resetLines();
        $this->w->writeGroup($group);

        return $bare;
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Check\Check $bare
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param int $lossStart
     */
    private function stageBInitialBlank(Check $bare, array $group, int $lossStart): bool
    {
        if (($group[0]->kind ?? null) !== NodeType::Paragraph) {
            return false;
        }
        // A literal leading BOM would become the source signature unless a blank line stands before it.
        if (str_starts_with($this->w->lines[0] ?? '', "\u{FEFF}")) {
            return true;
        }
        if (($this->w->parsed?->children()[0]->kind ?? null) === NodeType::Paragraph || count($this->w->lossLog) !== $lossStart) {
            return false;
        }
        if ($bare->losses === [] || $bare->escapes !== [] || $bare->forms !== [] || $bare->constructs !== []) {
            return false;
        }
        foreach ($bare->losses as [, $field]) {
            if ($field !== null) {
                return false;
            }
        }

        return true;
    }

    /**
     * Prepares the bulk kinds and the table repairs from the one bare comparison and places them.
     *
     * @param \MarkupCarve\Carve\Writer\Check\Check $bare
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     */
    private function stageBBareChoices(Check $bare, array $group): StageBChoices
    {
        if ($bare->constructs !== []) {
            $this->dropBehind($bare);
        }
        // A mismatch in an earlier line can ask for a later attribute-shaped line even when the bare parse still holds
        // its brace as text. Such a line reports no kind and needs no repair of its own.
        $bare->kinds()->dropTextBraceRepairs($group);
        // A parse that reads on from a tree node's own opener asks for its repair, not a bulk kind.
        foreach ($bare->readOn as $id => $opener) {
            unset($bare->constructs[$id]);
        }
        $reported = array_values($bare->constructs);
        $kinds = $bare->kinds()->constructKinds($group);
        $caseEight = Notes::earlyTextNoteClosers($this->w, $group, true);
        $rows = $bare->compare();
        $rows->repairBracketContent($group);
        $rows->repairNestedClosers($group);
        $this->escapeCommentText($bare, $group);
        $repairs = [];
        foreach ($bare->escapes as $escape) {
            if (!Check::has($bare->constructs, $escape)) {
                $repairs[] = $escape;
            }
        }
        array_push($repairs, ...$caseEight);
        $moved = $this->movedNoteOpeners($bare, $group, $caseEight !== []);
        $this->placeBulkKinds($bare, $group, $moved, $caseEight);

        return new StageBChoices($moved, $repairs, $reported, $kinds);
    }

    /**
     * The reported `[` openers that case eight moves to the early closer of a text note.
     *
     * @param \MarkupCarve\Carve\Writer\Check\Check $bare
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param bool $caseEight
     *
     * @return array<int, \MarkupCarve\Carve\Writer\Check\Escape>
     */
    private function movedNoteOpeners(Check $bare, array $group, bool $caseEight): array
    {
        $moved = [];
        if (!$caseEight && !$bare->earlyCloser) {
            return $moved;
        }
        $splitNotes = $this->splitTextNoteOpeners($group);
        foreach ($bare->constructs as $id => $escape) {
            $value = $escape->node->value ?? '';
            if (($value[$escape->at] ?? '') !== '[') {
                continue;
            }
            $sigil = $escape->at > 0 && $value[$escape->at - 1] === '^';
            if ($sigil || ($escape->at === 0 && isset($splitNotes[spl_object_id($escape->node)]))) {
                $moved[$id] = $escape;
            }
        }

        return $moved;
    }

    /**
     * Escapes every potential opener of each reported kind (bulk), the rows the bulk escapes need, and places the
     * candidate's escapes and forms.
     *
     * @param \MarkupCarve\Carve\Writer\Check\Check $bare
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param array<int, \MarkupCarve\Carve\Writer\Check\Escape> $moved
     * @param list<\MarkupCarve\Carve\Writer\Check\Escape> $caseEight
     */
    private function placeBulkKinds(Check $bare, array $group, array $moved, array $caseEight): void
    {
        $noKind = $moved + $bare->closers;
        foreach ($bare->escapes as $escape) {
            if (!Check::has($bare->constructs, $escape) && !isset($bare->lineEscapes[spl_object_id($escape->node)][$escape->at])) {
                Check::add($noKind, $escape);
            }
        }
        $bulkFrom = count($bare->escapes);
        $bare->kinds()->escapeKinds($group, $noKind);
        $rows = $bare->compare();
        $rows->repairExposedOwnerClosers($group, $bulkFrom);
        $rows->repairBracketContent($group);
        $rows->repairNestedClosers($group);
        $stray = $this->strayClosers($bare, $group, $caseEight);
        $bare->escapes = array_values(array_filter(
            $bare->escapes,
            static fn (Escape $escape): bool => !Check::has($moved, $escape) && !Check::has($stray, $escape),
        ));
        array_push($bare->escapes, ...$caseEight);
        $this->dropCaseEightCaret();
        $this->w->roundState()->addEscapes($bare->escapes);
        foreach ($bare->forms as $node) {
            if (!$rows->repairedBracketBelow($node)) {
                $this->w->roundState()->setForm($node);
            }
        }
    }

    /**
     * The closer escapes outside a text note that case eight makes unnecessary.
     *
     * @param \MarkupCarve\Carve\Writer\Check\Check $bare
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param list<\MarkupCarve\Carve\Writer\Check\Escape> $caseEight
     *
     * @return array<int, \MarkupCarve\Carve\Writer\Check\Escape>
     */
    private function strayClosers(Check $bare, array $group, array $caseEight): array
    {
        $stray = [];
        if ($caseEight === []) {
            return $stray;
        }
        $noteTexts = $this->textsInsideNotes($group);
        foreach ($bare->closers as $id => $escape) {
            if (isset($noteTexts[spl_object_id($escape->node)])) {
                continue;
            }
            $placed = false;
            foreach ($caseEight as $early) {
                $placed = $placed || ($early->node === $escape->node && $early->at === $escape->at);
            }
            if (!$placed) {
                $stray[$id] = $escape;
            }
        }

        return $stray;
    }

    /**
     * Escapes behind a node give way to a reported kind that opens inside that node, whose bulk escape repairs it
     * (carve#7701); a kind reported elsewhere leaves the node missing, so its case-six escape stays. A backtick behind a
     * reported backtick opener keeps its escape too (C2-W-088, C2-W-125).
     */
    private function dropBehind(Check $check): void
    {
        $ticks = false;
        $reportedIn = [];
        foreach ($check->constructs as $escape) {
            $ticks = $ticks || $escape->isTick();
            $reportedIn[spl_object_id($escape->node)] = true;
        }
        $kept = [];
        foreach ($check->escapes as $escape) {
            $owner = $check->behindOwners[spl_object_id($escape)] ?? null;
            if ($owner === null || ($ticks && $escape->isTick()) || !$this->holdsText($owner, $reportedIn)) {
                $kept[] = $escape;

                continue;
            }
            unset($check->marks[spl_object_id($escape->node)][$escape->at]);
        }
        $check->escapes = $kept;
    }

    /**
     * Whether `root` is one of `texts` or holds one.
     *
     * @param \MarkupCarve\Carve\Writer\Check\Node $root
     * @param array<int, true> $texts
     */
    private function holdsText(Node $root, array $texts): bool
    {
        $pending = [$root];
        while (($node = array_pop($pending)) !== null) {
            if ($node->kind === NodeType::Text && isset($texts[spl_object_id($node)])) {
                return true;
            }
            array_push($pending, ...$node->children());
        }

        return false;
    }

    /**
     * A line comment can erase its containing link before the comparison reaches its text opener.
     *
     * @param \MarkupCarve\Carve\Writer\Check\Check $check
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     */
    private function escapeCommentText(Check $check, array $group): void
    {
        if (!str_contains($check->source ?? '', '%%')) {
            return;
        }
        foreach (self::groupNodes($group) as $node) {
            if ($node->kind !== NodeType::Text) {
                continue;
            }
            $value = $node->value ?? '';
            for ($at = strpos($value, '%%'); $at !== false; $at = strpos($value, '%%', $at + 2)) {
                if ($at > 0 && ($value[$at - 1] === ' ' || $value[$at - 1] === "\t") && !$this->escapedAt($value, $at)) {
                    $check->escapes[] = new Escape($node, $at);
                }
            }
        }
    }

    /**
     * Whether an odd run of backslashes stands before `at` in `value`.
     */
    private function escapedAt(string $value, int $at): bool
    {
        $run = 0;
        while ($at - $run - 1 >= 0 && $value[$at - $run - 1] === '\\') {
            $run++;
        }

        return $run % 2 === 1;
    }

    /**
     * The texts inside inline notes, whose literal content can need its own closer repair beside a case-eight repair.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     *
     * @return array<int, true>
     */
    private function textsInsideNotes(array $group): array
    {
        $texts = [];
        $pending = [];
        foreach ($group as $root) {
            $pending[] = [$root, false];
        }
        while (($item = array_pop($pending)) !== null) {
            [$node, $inside] = $item;
            if ($node->kind === NodeType::Text) {
                if ($inside) {
                    $texts[spl_object_id($node)] = true;
                }

                continue;
            }
            foreach ($node->children() as $child) {
                $pending[] = [$child, $inside || $node->kind === NodeType::InlineFootnote];
            }
        }

        return $texts;
    }

    /**
     * A text note opener can straddle two adjacent text nodes of a supplied tree.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $roots
     *
     * @return array<int, true>
     */
    private function splitTextNoteOpeners(array $roots): array
    {
        $found = [];
        $pending = $roots;
        while (($node = array_pop($pending)) !== null) {
            $children = $node->children();
            for ($at = 1, $n = count($children); $at < $n; $at++) {
                $before = $children[$at - 1];
                $after = $children[$at];
                if (
                    $before->kind === NodeType::Text && str_ends_with($before->value ?? '', '^')
                    && $after->kind === NodeType::Text && str_starts_with($after->value ?? '', '[')
                ) {
                    $found[spl_object_id($after)] = true;
                }
            }
            array_push($pending, ...$children);
        }

        return $found;
    }

    /**
     * Case eight moves the escape from a link's leading caret to the early closer of the text note.
     */
    private function dropCaseEightCaret(): void
    {
        foreach ($this->w->caseEightLinks as $link) {
            if ($link->kind !== NodeType::Link) {
                continue;
            }
            $text = $link->children()[0] ?? null;
            if ($text === null || $text->kind !== NodeType::Text) {
                continue;
            }
            $id = spl_object_id($text);
            if (in_array(0, $this->w->escapes[$id] ?? [], true)) {
                $this->w->escapes[$id] = array_values(array_filter($this->w->escapes[$id], static fn (int $at): bool => $at !== 0));
            }
        }
    }
}
