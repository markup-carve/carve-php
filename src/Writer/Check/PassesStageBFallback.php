<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use MarkupCarve\Carve\Ast\NodeType;

/**
 * C2-W-088 Stage B after a failed verify parse: the reported-openers fallback, then the plain fallback, a port of
 * carve-js write-repair-stageb.ts `stageBFallback` to `escapeFailingLeaves`.
 *
 * @internal
 */
trait PassesStageBFallback
{
    /**
     * @var string
     */
    private const ASCII_PUNCTUATION = '!"#$%&\'()*+,-./:;<=>?@[\\]^_`{|}~';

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
        $verified->kinds()->dropTextBraceRepairs($group);
        $this->restore($original);
        $this->dropCaseEightCaret();
        $this->placeReportedOpeners($verified, $group, $choices);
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
        $plain = new PlainFallback($group[0], $this->save(), $fallback->forms, $verified->forms);
        if ($w->authored !== null) {
            $w->plainFallback = $plain;
        } elseif ($this->escapeFailingLeaves($group, $first, $plain) !== 'failed') {
            return;
        }
        $this->reportStageBLosses($group, $bareLosses, $verified, $lossStart);
    }

    /**
     * Rebuilds the reported-openers-only candidate from the bare text: the openers the bare or verify parse reported
     * and the repairs they asked for, outside the labels of collapsed references.
     *
     * @param \MarkupCarve\Carve\Writer\Check\Check $verified
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param \MarkupCarve\Carve\Writer\Check\StageBChoices $choices
     */
    private function placeReportedOpeners(Check $verified, array $group, StageBChoices $choices): void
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
     * C2-W-088: the plain fallback of a group whose authored source did not read back either.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param bool $first
     */
    public function deferredPlainFallback(array $group, bool $first): bool
    {
        $plain = $this->w->plainFallback;
        $this->w->plainFallback = null;

        return $plain !== null && $plain->host === ($group[0] ?? null)
            && $this->escapeFailingLeaves($group, $first, $plain) === 'kept';
    }

    /**
     * C2-W-088, plain fallback: escapes every ASCII punctuation character of each leaf block, title and caption that did
     * not read back.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param bool $first
     * @param \MarkupCarve\Carve\Writer\Check\PlainFallback $plain
     *
     * @return 'kept'|'refused'|'failed'
     */
    private function escapeFailingLeaves(array $group, bool $first, PlainFallback $plain): string
    {
        $saved = $this->save();
        $this->restoreKeepingLosses($plain->candidate);
        $lead = $first && !$this->w->blankFirst;
        $texts = $this->failingTexts($group, $lead);
        if ($texts === null) {
            return 'refused';
        }
        // A second format takes a broken reference verbatim and the text around it bare, so its texts come first.
        $references = $this->failedTexts($group, $lead)->insideReferences($group, $texts);
        $result = 'failed';
        if ($references !== [] && count($references) < count($texts)) {
            $result = $this->verifyPlain($group, $lead, $references, $plain->forms);
            $texts = $result === 'failed' ? $this->failingTexts($group, $lead) : [];
        }
        if ($texts === null) {
            return 'refused';
        }
        if ($result === 'failed') {
            $result = $this->verifyPlain($group, $lead, $texts, $plain->forms);
        }
        // The bulk candidate asked for its forms beside marks that are escaped now, so they come last.
        if ($result === 'failed' && array_diff_key($this->byId($plain->earlier), $this->byId($plain->forms)) !== []) {
            $result = $this->verifyPlain($group, $lead, [], $plain->earlier);
        }
        if ($result === 'failed') {
            $this->restore($saved);
        }

        return $result;
    }

    /**
     * The texts of `$group` that do not read back; null where the repair budget is spent, which refuses the group.
     *
     * @phpstan-impure
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param bool $lead
     *
     * @return list<\MarkupCarve\Carve\Writer\Check\Node>|null
     */
    private function failingTexts(array $group, bool $lead): ?array
    {
        $saved = $this->save();
        $texts = $this->failedTexts($group, $lead)->of($group);
        $this->restore($saved);
        if ($texts === null) {
            $this->w->refuse($group[0]);
        }

        return $texts;
    }

    /**
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param bool $lead
     */
    private function failedTexts(array $group, bool $lead): FailedTexts
    {
        return new FailedTexts($this->w, function (Node $block) use ($group, $lead): ?Node {
            // A sole block was read with its group.
            if (count($group) === 1 && $block === $group[0] && $this->w->parsed !== null) {
                return $this->w->parsed;
            }
            $this->rewrite([$block]);

            return $this->w->exhausted() ? null
                : Compare::parseChunk($this->w, $this->stageBSource($lead && $block === $group[0]));
        });
    }

    /**
     * Adds the escapes of `$texts` and the braced `$forms`, and verifies the group.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param bool $lead
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $texts
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $forms
     *
     * @return 'kept'|'refused'|'failed'
     */
    private function verifyPlain(array $group, bool $lead, array $texts, array $forms): string
    {
        foreach ($texts as $text) {
            $this->escapePunctuation($text);
        }
        foreach ($forms as $node) {
            $this->w->roundState()->setForm($node);
        }
        $this->rewrite($group);
        if (!$this->withinBudget($group)) {
            return 'refused';
        }
        if (!$this->stageBReadsBack($group, $lead) && !$this->losesOnlyLineEnds($group)) {
            return 'failed';
        }
        $this->w->plainKept = true;
        $this->finishStageBLint($group, $lead);

        return 'kept';
    }

    /**
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $nodes
     *
     * @return array<int, true>
     */
    private function byId(array $nodes): array
    {
        return array_fill_keys(array_map(spl_object_id(...), $nodes), true);
    }

    private function escapePunctuation(Node $text): void
    {
        $id = spl_object_id($text);
        $value = $text->value ?? '';
        $offsets = [];
        $length = strlen($value);
        for ($at = strcspn($value, self::ASCII_PUNCTUATION); $at < $length; $at += strcspn($value, self::ASCII_PUNCTUATION, $at)) {
            $offsets[] = $at++;
        }
        // Every escape of the candidate stands before such a character too.
        $this->w->escapes[$id] = $offsets;
        $this->w->escaped[$id] = $text;
    }

    /**
     * C2-W-117: whether the last parse holds the group without the CRs at its line ends.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     */
    private function losesOnlyLineEnds(array $group): bool
    {
        $lines = new BlankCrLines();

        return $lines->written($this->w) && $lines->losesOnlyEnds($group, $this->w->parsed?->children() ?? []);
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
     * Adds the repairs, forms and kinds a failed parse asks for; false where it asks for nothing the candidate
     * lacks. A kind it reports newly is escaped at every potential opener of its leaf block, as in the first round.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param \MarkupCarve\Carve\Writer\Check\Check $failed
     */
    private function addRequested(array $group, Check $failed): bool
    {
        $escapes = $this->missingEscapes($group, $failed);
        $forms = $this->missingForms($failed);
        $this->w->roundState()->addEscapes($escapes);
        foreach ($forms as $node) {
            $this->w->roundState()->setForm($node);
        }

        return $escapes !== [] || $forms !== [];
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
        $later = (new BracketChains($failed))->laterClosers();
        foreach ([...(new CloserChains($failed, $group))->later(), ...$later] as $escape) {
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
}
