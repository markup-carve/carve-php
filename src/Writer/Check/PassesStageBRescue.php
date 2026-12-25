<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Generated\WriterDelimiters as Marks;
use MarkupCarve\Carve\Generated\WriterInline as Atom;
use MarkupCarve\Carve\Generated\WriterPositions as Position;
use MarkupCarve\Carve\Writer\BraceBlock;

/**
 * C2-W-088 Stage B after a failed verify parse: the reported-openers fallback, the quote-aware and depth-cap rescues and
 * the kind rescue, a port of carve-js write-repair-stageb.ts `stageBFallback` to `stageBKindRescue`.
 *
 * @internal
 */
trait PassesStageBRescue
{
    /**
     * Keeps only reported openers when the complete candidate did not read back.
     *
     * @param \MarkupCarve\Carve\Writer\Check\Node $document
     * @param list<array{\MarkupCarve\Carve\Writer\Check\Node, string|null}> $bareLosses
     * @param \MarkupCarve\Carve\Writer\Check\Check $verified
     * @param \MarkupCarve\Carve\Writer\Check\GroupSnapshot $original
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param bool $first
     * @param int $lossStart
     * @param \MarkupCarve\Carve\Writer\Check\StageBChoices $choices
     */
    private function stageBFallback(
        Node $document,
        array $bareLosses,
        Check $verified,
        GroupSnapshot $original,
        array $group,
        bool $first,
        int $lossStart,
        StageBChoices $choices,
    ): void {
        $w = $this->w;
        if ($this->settleNoteForm($document, $group, $first && !$w->blankFirst)) {
            return;
        }
        $preferKinds = false;
        $capRuns = $this->depthCapRuns(self::groupNodes($group), $group, $preferKinds);
        $verified->kinds()->dropTextBraceRepairs($group);
        $verifiedKinds = $verified->kinds()->constructKinds($group);
        $bulk = $this->save();
        $this->restore($original);
        $this->dropCaseEightCaret();
        $verifiedRepairs = $this->placeReportedOpeners($verified, $group, $choices);
        $this->rewrite($group);
        // C2-W-133: the fallback's write is charged like every other one before it is parsed.
        if (!$this->withinBudget($group)) {
            return;
        }
        $lead = $first && !$w->blankFirst;
        if ($this->stageBReadsBack($group, $lead)) {
            $this->finishStageBLint($group, $lead);

            return;
        }
        $fallback = $this->stageBCompare($document, $group, $lead, $w->parsed);
        if (count($w->lossLog) > $lossStart && $this->onlyUnspelledLost($group, $first, $lossStart, $w->parsed, $fallback->compare())) {
            return;
        }
        if ($w->noteRounds) {
            $this->settlePendingNote($document, $group, $first, $fallback);

            return;
        }
        $fallback->kinds()->dropTextBraceRepairs($group);
        $fallbackKinds = $fallback->kinds()->constructKinds($group);
        if (
            $this->quoteRescued($group, $first, $fallback)
            // A capped text before the final bracket construct needs the first reading kind round. The stack
            // approximation can read back with later escapes, which are safe but not that round's spelling.
            || (!$preferKinds && $capRuns !== [] && $this->depthCapRescued($group, $first, $bulk, $capRuns))
        ) {
            return;
        }
        // Structural losses get ordinary recovery. Only a lost kind needs
        // the additional dash escapes before that recovery can run.
        $losses = $verified->losses ?: $bareLosses;
        $fallbackRepairs = in_array('kind', array_column($losses, 1), true)
            ? $this->dashRepairs(self::groupNodes($group)) : [];
        $forms = $this->uniqueNodes([...$verified->forms, ...$fallback->forms]);
        $behind = $this->textsBehindBraced($group, $bulk, $forms);
        foreach ($fallback->escapes as $escape) {
            $closes = $escape->at === 0 && ($escape->node->value[0] ?? '') === Marks::RBRACE;
            if (!Check::has($fallback->constructs, $escape) && !($closes && isset($behind[spl_object_id($escape->node)]))) {
                $fallbackRepairs[] = $escape;
            }
        }
        $rescue = new KindRescue(
            $document,
            $bulk,
            [...$choices->reported, ...array_values($verified->constructs), ...array_values($fallback->constructs)],
            [$choices->kinds, $verifiedKinds, $fallbackKinds],
            [...$verifiedRepairs, ...$fallbackRepairs, ...$fallback->dashRepairs],
            $forms,
            (new JoinedSigns())->repairs(self::groupNodes($group)),
        );
        if (!$this->kindRescueNowOrLater($group, $first, $rescue)) {
            $this->reportStageBLosses($group, $bareLosses, $verified, $lossStart);
        }
    }

    /**
     * C2-W-125: a bare pair that read on past its closer took the text behind it, so its first `}` asks for a backslash.
     * The kind rescue writes the pair braced, and no repair puts one there. The texts directly behind such a pair, by id.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param \MarkupCarve\Carve\Writer\Check\GroupSnapshot $bulk
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $forms The braced forms the rescue adds to those of `$bulk`.
     *
     * @return array<int, true>
     */
    private function textsBehindBraced(array $group, GroupSnapshot $bulk, array $forms): array
    {
        $braced = $bulk->forms;
        foreach ($forms as $node) {
            $braced[spl_object_id($node)] = 1;
        }
        $texts = [];
        foreach ($braced === [] ? [] : self::groupNodes($group) as $node) {
            foreach ($node->slotLists() as $children) {
                foreach ($children as $at => $child) {
                    $before = $children[$at - 1] ?? null;
                    if ($child->kind === NodeType::Text && $before !== null && ($braced[spl_object_id($before)] ?? 0) > 0) {
                        $texts[spl_object_id($child)] = true;
                    }
                }
            }
        }

        return $texts;
    }

    /**
     * Rebuilds the reported-openers-only candidate from the bare text: the openers the bare or verify parse reported
     * and the repairs they asked for, outside the labels of collapsed references. Returns the verify parse's repairs.
     *
     * @param \MarkupCarve\Carve\Writer\Check\Check $verified
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param \MarkupCarve\Carve\Writer\Check\StageBChoices $choices
     *
     * @return list<\MarkupCarve\Carve\Writer\Check\Escape>
     */
    private function placeReportedOpeners(Check $verified, array $group, StageBChoices $choices): array
    {
        $labelTexts = $this->collapsedReferenceTexts($group);
        $reported = array_values(array_filter(
            [...$choices->reported, ...array_values($verified->constructs)],
            static fn (Escape $escape): bool => !Check::has($choices->moved, $escape),
        ));
        $verifiedRepairs = array_values(array_filter(
            $verified->escapes,
            static fn (Escape $escape): bool => !Check::has($verified->constructs, $escape)
                && !isset($labelTexts[spl_object_id($escape->node)]),
        ));
        $this->w->roundState()->addEscapes(array_values(array_filter(
            [...$reported, ...$choices->repairs, ...$verifiedRepairs],
            fn (Escape $escape): bool => !isset($labelTexts[spl_object_id($escape->node)])
                || !$this->changesLabelKey($escape, $labelTexts[spl_object_id($escape->node)]),
        )));
        if ($this->w->noteRounds) {
            $this->closeFreedNotes($group, $reported);
        }

        return $verifiedRepairs;
    }

    /**
     * One bounded candidate for a quoted attribute opener or an opener exposed by the fallback. True when the group is
     * settled here.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param bool $first
     * @param \MarkupCarve\Carve\Writer\Check\Check $fallback
     */
    private function quoteRescued(array $group, bool $first, Check $fallback): bool
    {
        if (!str_contains(implode("\n", $this->w->lines), Position::OUTPUT_QUOTE)) {
            return false;
        }
        [$found, $quotes] = $this->quotedAttributeOpeners(self::groupNodes($group));
        $added = [...array_values($fallback->constructs), ...$quotes];
        if (!$found || $added === []) {
            return false;
        }
        $saved = $this->save();
        $this->w->roundState()->addEscapes($added);

        return $this->verifyRescue($group, $first, $saved);
    }

    /**
     * Writes and verifies a rescue candidate once; keeps it where it reads back and restores `saved` otherwise. True
     * when the group is settled, refused included.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param bool $first
     * @param \MarkupCarve\Carve\Writer\Check\GroupSnapshot $saved
     */
    private function verifyRescue(array $group, bool $first, GroupSnapshot $saved): bool
    {
        $this->rewrite($group);
        if (!$this->withinBudget($group)) {
            return true;
        }
        $lead = $first && !$this->w->blankFirst;
        if ($this->stageBReadsBack($group, $lead)) {
            $this->finishStageBLint($group, $lead);

            return true;
        }
        $this->restore($saved);

        return false;
    }

    /**
     * Quote offsets in apparent attribute values with a literal brace opener, in one text scan, and whether any text
     * has such a value.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $nodes
     *
     * @return array{bool, list<\MarkupCarve\Carve\Writer\Check\Escape>}
     */
    private function quotedAttributeOpeners(array $nodes): array
    {
        $escapes = [];
        $found = false;
        foreach ($nodes as $node) {
            if ($node->kind !== NodeType::Text) {
                continue;
            }
            $value = $node->value ?? '';
            for ($at = strpos($value, Marks::LBRACE); $at !== false; $at = strpos($value, Marks::LBRACE, $at + 1)) {
                $quote = $this->quoteBeforeValueBrace($value, $at);
                if ($quote === null) {
                    continue;
                }
                $found = true;
                if ($quote[1]) {
                    $escapes[] = new Escape($node, $quote[0]);
                }
            }
        }

        return [$found, $escapes];
    }

    /**
     * The quote that opens the apparent value of the key behind the brace at `brace`, and whether a `{` stands in that
     * value before its closing quote. Each scan stops at the next brace or quote, so brace-run work stays linear.
     *
     * @return array{int, bool}|null
     */
    private function quoteBeforeValueBrace(string $value, int $brace): ?array
    {
        $at = $brace + 1;
        $keyStart = $at;
        $length = strlen($value);
        $at += strcspn($value, " \t" . Marks::ATTRIBUTE_SEPARATOR . Marks::LBRACE . Position::OUTPUT_QUOTE, $at);
        if (!BraceBlock::isKey(substr($value, $keyStart, $at - $keyStart))) {
            return null;
        }
        $at += strspn($value, " \t", $at);
        if (($value[$at] ?? '') !== Marks::ATTRIBUTE_SEPARATOR) {
            return null;
        }
        $at++;
        $at += strspn($value, " \t", $at);
        if (($value[$at] ?? '') !== Position::OUTPUT_QUOTE) {
            return null;
        }
        $quote = $at++;
        $at += strcspn($value, Position::OUTPUT_QUOTE . Marks::LBRACE, $at);

        return [$quote, $at < $length && $value[$at] === Marks::LBRACE];
    }

    /**
     * C2-W-088: one more candidate for literal bracket runs the reader cuts at C2-I-118.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param bool $first
     * @param \MarkupCarve\Carve\Writer\Check\GroupSnapshot $bulk
     * @param array<int, array{\MarkupCarve\Carve\Writer\Check\Node, list<int>}> $capRuns
     */
    private function depthCapRescued(array $group, bool $first, GroupSnapshot $bulk, array $capRuns): bool
    {
        $saved = $this->save();
        $this->restore($bulk);
        $changed = false;
        foreach ($capRuns as $id => [$node, $offsets]) {
            $old = $this->w->escapes[$id] ?? [];
            $merged = array_values(array_unique([...$old, ...$offsets]));
            sort($merged);
            if (count($merged) === count($old)) {
                continue;
            }
            $this->w->escapes[$id] = $merged;
            $this->w->escaped[$id] = $node;
            $changed = true;
        }
        if (!$changed) {
            $this->restore($saved);

            return false;
        }

        return $this->verifyRescue($group, $first, $saved);
    }

    /**
     * The brackets after the first C2-I-118 cap of each unbroken run, by text node.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $nodes
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param bool $preferKinds Whether a bracket construct follows the final capped text in the group.
     *
     * @return array<int, array{\MarkupCarve\Carve\Writer\Check\Node, list<int>}>
     */
    private function depthCapRuns(array $nodes, array $group, bool &$preferKinds): array
    {
        $runs = [];
        foreach ($nodes as $node) {
            if ($node->kind !== NodeType::Text) {
                continue;
            }
            $value = $node->value ?? '';
            $offsets = [];
            $length = strlen($value);
            for ($at = strpos($value, Atom::OPEN); $at !== false && $at < $length; $at = strpos($value, Atom::OPEN, $at)) {
                $run = strspn($value, Atom::OPEN, $at);
                for ($extra = $at + Tables::INLINE_DEPTH; $extra < $at + $run; $extra++) {
                    $offsets[] = $extra;
                }
                $at += $run;
            }
            if ($offsets !== []) {
                $runs[spl_object_id($node)] = [$node, $offsets];
            }
        }
        $stack = (new DepthCapStack($this->w))->escapes($group);
        foreach ($stack as $id => [$node, $offsets]) {
            $runs[$id] = [$node, [...$runs[$id][1] ?? [], ...$offsets]];
        }
        $preferKinds = $stack !== [] && $this->cappedRunBeforeConstruct($group, $runs);

        return $runs;
    }

    /**
     * The last capped text before a bracket construct is judged by the kind rounds, not the stack's safe bulk form.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param array<int, array{\MarkupCarve\Carve\Writer\Check\Node, list<int>}> $runs
     */
    private function cappedRunBeforeConstruct(array $group, array $runs): bool
    {
        $pending = array_reverse($group);
        $seenCap = false;
        $laterConstruct = false;
        while (($node = array_pop($pending)) !== null) {
            if (isset($runs[spl_object_id($node)])) {
                foreach ($runs[spl_object_id($node)][1] as $at) {
                    if (($node->value[$at] ?? '') === Atom::OPEN) {
                        $seenCap = true;
                        $laterConstruct = false;
                    }
                }
            } elseif ($seenCap && in_array($node->kind, Position::BRACKETED_KINDS, true)) {
                $laterConstruct = true;
            }
            foreach (array_reverse($node->writtenInlines()) as $child) {
                $pending[] = $child;
            }
        }

        return $laterConstruct;
    }

    /**
     * The key of the reference of each text in the label of a collapsed or shortcut reference. An escape there would
     * change that key.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     *
     * @return array<int, string>
     */
    private function collapsedReferenceTexts(array $group): array
    {
        $texts = [];
        $pending = [];
        foreach ($group as $root) {
            $pending[] = [$root, null];
        }
        while (($item = array_pop($pending)) !== null) {
            [$node, $label] = $item;
            if ($node->kind === NodeType::Text) {
                if ($label !== null) {
                    $texts[spl_object_id($node)] = $label;
                }

                continue;
            }
            $form = $node->field('refForm');
            $reference = ($node->kind === NodeType::Link || $node->kind === NodeType::Image)
                && ($form === 'collapsed' || $form === 'shortcut');
            $inside = $label ?? ($reference ? $node->string('key') ?? '' : null);
            foreach ($node->children() as $child) {
                $pending[] = [$child, $inside];
            }
        }

        return $texts;
    }

    /**
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $nodes
     *
     * @return list<\MarkupCarve\Carve\Writer\Check\Node>
     */
    private function uniqueNodes(array $nodes): array
    {
        $seen = [];
        foreach ($nodes as $node) {
            $seen[spl_object_id($node)] = $node;
        }

        return array_values($seen);
    }

    /**
     * A form that reads back keeps its bytes (carve#7872): where the authored-block fallback can still take the group,
     * the kind rescue waits until that fallback has failed. True when the group is settled here.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param bool $first
     * @param \MarkupCarve\Carve\Writer\Check\KindRescue $rescue
     */
    private function kindRescueNowOrLater(array $group, bool $first, KindRescue $rescue): bool
    {
        if ($this->w->authored === null) {
            return $this->stageBKindRescue($group, $first, $rescue) !== 'failed';
        }
        if (!$rescue->isEmpty()) {
            $this->w->deferredRescue = [$group[0], $rescue];
        }

        return false;
    }

    /**
     * C2-W-088: the deferred kind rescue of a group whose authored-block fallback did not read back either.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param bool $first
     */
    public function deferredKindRescue(array $group, bool $first): bool
    {
        $deferred = $this->w->deferredRescue;
        $this->w->deferredRescue = null;
        if ($deferred === null || $group === [] || $deferred[0] !== $group[0]) {
            return false;
        }

        return $this->stageBKindRescue($group, $first, $deferred[1]) === 'kept';
    }

    /**
     * C2-W-088: the bulk candidate plus every potential opener of every kind the bare, verify or fallback parse reported
     * (carve#7872), with the repairs and braced forms those parses asked for. Each failed parse adds what it asks for,
     * until the candidate reads back or a round asks for nothing new (carve#7876).
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param bool $first
     * @param \MarkupCarve\Carve\Writer\Check\KindRescue $rescue
     *
     * @return 'kept'|'refused'|'failed'
     */
    private function stageBKindRescue(array $group, bool $first, KindRescue $rescue): string
    {
        if ($rescue->isEmpty()) {
            return 'failed';
        }
        $saved = $this->save();
        // A deferred rescue runs after the losses were reported; the caller takes them back only when it reads back.
        $this->restoreKeepingLosses($rescue->bulk);
        $kinds = new Check($this->w);
        $kinds->stageB = true;
        $kinds->escapes = $this->uniqueEscapes($rescue->reported);
        $kinds->kinds()->escapeReportedKinds($rescue->kinds);
        $this->w->roundState()->addEscapes([...$kinds->escapes, ...$rescue->repairs, ...$rescue->heads]);
        foreach ($rescue->forms as $node) {
            $this->w->roundState()->setForm($node);
        }
        $lead = $first && !$this->w->blankFirst;
        $this->cappedWait = 0;
        $this->cappedBackoff = 1;
        $nest = new NestRounds($this->w, $group);
        $walks = new InlineWalks();
        $brackets = new BracketRounds($this->w, $group);
        while (true) {
            $this->rewrite($group);
            if (!$this->withinBudget($group)) {
                return 'refused';
            }
            if ($this->stageBReadsBack($group, $lead)) {
                $this->finishStageBLint($group, $lead);

                return 'kept';
            }
            $failed = $this->stageBCompare($rescue->document, $group, $lead, $this->w->parsed, true);
            $jumped = $this->cappedAhead($rescue->document, $group, $lead, $failed, $brackets);
            if ($jumped === 'refused') {
                return 'refused';
            }
            if ($jumped === 'kept') {
                $this->finishStageBLint($group, $lead);

                return 'kept';
            }
            if ($jumped === 'moved') {
                continue;
            }
            if (!$this->addRequested($group, $failed, $nest, $walks)) {
                $pastCap = $brackets->lines()->pastCap();
                if ($pastCap === []) {
                    break;
                }
                $this->w->roundState()->addEscapes($pastCap);

                continue;
            }
            $walked = $this->walkAhead($rescue->document, $group, $lead, $walks);
            if ($walked === true) {
                continue;
            }
            if ($walked === null || !$this->nestAhead($rescue->document, $group, $lead, $nest, $walks)) {
                return 'refused';
            }
        }
        $this->restore($saved);

        return 'failed';
    }

    /**
     * C2-W-125 case four. A regrouped run can hide later literal hyphens
     * from the comparison. Recover all of them together on a failed group.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $nodes
     *
     * @return list<\MarkupCarve\Carve\Writer\Check\Escape>
     */
    private function dashRepairs(array $nodes): array
    {
        $repairs = [];
        foreach ($nodes as $node) {
            foreach ($node->slotLists() as $children) {
                $dash = false;
                foreach ($children as $child) {
                    if (
                        $dash && $child->kind === NodeType::Text && str_starts_with($child->value ?? '', Atom::HYPHEN)
                        && !in_array(0, $this->w->escapesOf($child), true)
                    ) {
                        $repairs[] = new Escape($child, 0);
                    }
                    $dash = $child->kind === NodeType::SmartPunctuation && $child->field('attrs') === null
                        && in_array($child->string('source'), [Tables::SMART_SOURCES['en_dash'], Tables::SMART_SOURCES['em_dash']], true);
                }
            }
        }

        return $repairs;
    }

    /**
     * Restores the choices of `saved` and keeps the losses reported since.
     */
    private function restoreKeepingLosses(GroupSnapshot $saved): void
    {
        $losses = $this->w->lossLog;
        $lost = $this->w->lost;
        $this->restore($saved);
        $this->w->lossLog = $losses;
        $this->w->lost = $lost;
    }

    /**
     * Adds the repairs, forms and kinds a failed rescue parse asks for; false where it asks for nothing the candidate
     * lacks. A kind it reports newly is escaped at every potential opener of its leaf block, as in the first round.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param \MarkupCarve\Carve\Writer\Check\Check $failed
     * @param \MarkupCarve\Carve\Writer\Check\NestRounds|null $nest Takes the escapes that are added.
     * @param \MarkupCarve\Carve\Writer\Check\InlineWalks|null $walks Takes them too.
     */
    private function addRequested(array $group, Check $failed, ?NestRounds $nest = null, ?InlineWalks $walks = null): bool
    {
        $escapes = $this->missingEscapes($group, $failed);
        $forms = $this->missingForms($failed);
        $this->w->roundState()->addEscapes($escapes);
        foreach ($forms as $node) {
            $this->w->roundState()->setForm($node);
        }
        $pure = $forms === [] && $failed->retracted === [];
        $nest?->add($escapes, $pure, $failed->braceStreams);
        $walks?->add($pure ? $escapes : [], $failed->longLists);

        return $escapes !== [] || $forms !== [];
    }

    /**
     * The escapes `addRequested` adds for the failed parse; none where it changes anything else too.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param \MarkupCarve\Carve\Writer\Check\Check $failed
     *
     * @return list<\MarkupCarve\Carve\Writer\Check\Escape>
     */
    public function requestedEscapes(array $group, Check $failed): array
    {
        return $failed->retracted === [] && $this->missingForms($failed) === [] ? $this->missingEscapes($group, $failed) : [];
    }

    /**
     * The nodes whose form a failed parse asks for and the candidate has not changed yet.
     *
     * @return array<int, \MarkupCarve\Carve\Writer\Check\Node>
     */
    private function missingForms(Check $failed): array
    {
        $forms = [];
        foreach ($failed->forms as $node) {
            if (!isset($this->w->forms[spl_object_id($node)])) {
                $forms[spl_object_id($node)] = $node;
            }
        }

        return $forms;
    }

    /**
     * The escapes a failed parse asks for and the candidate lacks.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param \MarkupCarve\Carve\Writer\Check\Check $failed
     *
     * @return list<\MarkupCarve\Carve\Writer\Check\Escape>
     */
    private function missingEscapes(array $group, Check $failed): array
    {
        $failed->kinds()->dropTextBraceRepairs($group);
        $kinds = new Check($this->w);
        $kinds->stageB = true;
        $kinds->escapes = array_values($failed->constructs);
        $kinds->kinds()->escapeReportedKinds([$failed->kinds()->constructKinds($group)]);
        $escapes = [];
        $newOffsets = [];
        foreach ([...$kinds->escapes, ...$failed->escapes] as $escape) {
            $repair = !Check::has($failed->constructs, $escape) || in_array($escape, $kinds->escapes, true);
            $id = spl_object_id($escape->node);
            if (
                $repair && !isset($newOffsets[$id][$escape->at])
                && !in_array($escape->at, $this->w->escapesOf($escape->node), true)
            ) {
                $escapes[] = $escape;
                $newOffsets[$id][$escape->at] = true;
            }
        }
        $chains = new BracketChains($failed);
        $bulkCapped = $this->cappedEnds($failed) === null ? $chains->cappedOpeners($group, $escapes) : [];
        foreach ([...(new CloserChains($failed, $group))->later(), ...$chains->laterClosers(), ...$bulkCapped] as $escape) {
            $id = spl_object_id($escape->node);
            if (
                !isset($newOffsets[$id][$escape->at])
                && !in_array($escape->at, $this->w->escapesOf($escape->node), true)
            ) {
                $escapes[] = $escape;
                $newOffsets[$id][$escape->at] = true;
            }
        }

        return $escapes;
    }

    /**
     * @param list<\MarkupCarve\Carve\Writer\Check\Escape> $escapes
     *
     * @return list<\MarkupCarve\Carve\Writer\Check\Escape>
     */
    private function uniqueEscapes(array $escapes): array
    {
        $seen = [];
        foreach ($escapes as $escape) {
            $seen[spl_object_id($escape)] = $escape;
        }

        return array_values($seen);
    }
}
