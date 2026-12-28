<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use Generator;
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
        // C2-W-124: a node over a blank line never reads back, so its group is settled where every text of it does.
        if ($verified->settlesByText && $verified->changes() === 0) {
            $this->reportStageBLosses($group, $verified->losses, $verified, $lossStart);

            return;
        }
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
        if (
            $this->keepMovedOpeners($group, $lead, $verified, $choices)
            || $this->restoreAttributeQuotes($group, $lead, $fallback) || $this->keepBareCarets($group, $lead)
        ) {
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
     * C2-W-125 case eight: the verify parse can report a moved opener again. Its escape takes the note from the caret
     * pair, so the candidate that fails with it is written once more with those openers bare.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param bool $lead
     * @param \MarkupCarve\Carve\Writer\Check\Check $verified
     * @param \MarkupCarve\Carve\Writer\Check\StageBChoices $choices
     */
    private function keepMovedOpeners(array $group, bool $lead, Check $verified, StageBChoices $choices): bool
    {
        $moved = [];
        foreach ($choices->moved as $escape) {
            $moved[spl_object_id($escape->node)][$escape->at] = true;
        }
        $again = array_filter(
            $verified->constructs,
            static fn (Escape $escape): bool => isset($moved[spl_object_id($escape->node)][$escape->at]),
        );

        return $again !== [] && $this->keepsForm($group, $lead, function () use ($again): void {
            foreach ($again as $escape) {
                $this->w->roundState()->removeEscape($escape);
            }
        });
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
     * C2-W-088, plain fallback: escapes every ASCII punctuation character of the texts that do not read back, step by step
     * until the group does.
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
        foreach ($this->plainSteps($group, $lead, $plain) as $changed) {
            if ($changed === null) {
                $this->w->refuse($group[0]);

                return 'refused';
            }
            $result = $changed ? $this->verifyPlain($group, $lead) : 'failed';
            if ($result !== 'failed') {
                return $result;
            }
        }
        $this->restore($saved);

        return 'failed';
    }

    /**
     * The steps of the plain fallback; each adds escapes or forms to the one before. A step yields whether it changed the
     * group, null where the repair budget is spent.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param bool $lead
     * @param \MarkupCarve\Carve\Writer\Check\PlainFallback $plain
     *
     * @return \Generator<int, bool|null>
     */
    private function plainSteps(array $group, bool $lead, PlainFallback $plain): Generator
    {
        $failed = $this->failedTexts($group, $lead);
        $texts = $this->failingTexts($failed, $group, true);
        $this->setForms($plain->forms);
        // Where references are the cause, a second format takes them verbatim and would write the text around them bare.
        $inside = $failed->insideReferences($group);
        $references = array_filter($texts ?? [], static fn (Node $text): bool => isset($inside[spl_object_id($text)]));
        if ($references !== [] && count($references) < count($texts ?? [])) {
            yield $this->escapePunctuation($references);

            $texts = $this->failingTexts($failed, $group, true);
        }

        yield $texts === null ? null : $this->escapePunctuation($texts) || $plain->forms !== [];

        // What still fails does so through a cell beside it.
        $texts = $this->failingTexts($failed, $group, false);
        if ($texts !== null) {
            yield $this->escapeMissing((new RowBackticks($this->w))->paired($group, $texts));
            yield $this->respellBesideTargets($group);

            $texts = $this->failingTexts($failed, $group, false);
        }

        yield $texts === null ? null : $this->escapePunctuation($texts);

        // The bulk candidate asked for its forms beside marks that are escaped now, so they come late.
        $this->setForms($plain->earlier);

        $asked = array_map(spl_object_id(...), $plain->forms);

        yield array_diff(array_map(spl_object_id(...), $plain->earlier), $asked) !== [];

        $this->w->nearest = $this->save();

        yield $this->escapePunctuation($failed->textsBelow($group));
        yield $this->respellBesideTargets($group);
    }

    /**
     * The texts of `$group` that do not read back; null where the repair budget is spent.
     *
     * @phpstan-impure
     *
     * @param \MarkupCarve\Carve\Writer\Check\FailedTexts $failed
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param bool $cells
     *
     * @return list<\MarkupCarve\Carve\Writer\Check\Node>|null
     */
    private function failingTexts(FailedTexts $failed, array $group, bool $cells): ?array
    {
        $saved = $this->save();
        $texts = $failed->of($group, $cells);
        $this->restore($saved);

        return $texts;
    }

    /**
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param bool $lead
     */
    private function failedTexts(array $group, bool $lead): FailedTexts
    {
        $writer = $this->w->groupWriter;
        $readAlone = function (Node $block, ?string $known) use ($group, $lead): ?Node {
            // A sole block was read with its group.
            if (count($group) === 1 && $block === $group[0] && $this->w->parsed !== null) {
                return $this->w->parsed;
            }
            $this->rewrite([$block], $known === null ? null : explode("\n", $known));

            return $this->w->exhausted() ? null
                : Compare::parseChunk($this->w, $this->stageBSource($lead && $block === $group[0]));
        };

        return new FailedTexts($this->w, $readAlone, $writer instanceof TreeGroupWriter && !$writer->hasLayout());
    }

    /**
     * Whether the group reads back with the choices made so far.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param bool $lead
     *
     * @return 'kept'|'refused'|'failed'
     */
    private function verifyPlain(array $group, bool $lead): string
    {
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
     */
    private function setForms(array $nodes): void
    {
        foreach ($nodes as $node) {
            $this->w->roundState()->setForm($node);
        }
    }

    /**
     * Escapes every ASCII punctuation character of `$texts`; false where each stands escaped already.
     *
     * @param array<\MarkupCarve\Carve\Writer\Check\Node> $texts
     */
    private function escapePunctuation(array $texts): bool
    {
        $changed = false;
        foreach ($texts as $text) {
            $value = $text->value ?? '';
            $held = $this->w->escapesOf($text);
            $offsets = array_fill_keys($held, true);
            $length = strlen($value);
            for ($at = strcspn($value, self::ASCII_PUNCTUATION); $at < $length; $at += strcspn($value, self::ASCII_PUNCTUATION, $at)) {
                $offsets[$at++] = true;
            }
            if (count($offsets) === count($held)) {
                continue;
            }
            ksort($offsets);
            $id = spl_object_id($text);
            $this->w->escapes[$id] = array_keys($offsets);
            $this->w->escaped[$id] = $text;
            $changed = true;
        }

        return $changed;
    }

    /**
     * Spells the backtick runs of the rows that hold a link target with a backtick; false where there is none.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     */
    private function respellBesideTargets(array $group): bool
    {
        $spelled = (new RowBackticks($this->w))->besideTargets($group);
        $offsets = [];
        foreach ($spelled as [$run, $escaped]) {
            if ($run->text === null) {
                continue;
            }
            $id = spl_object_id($run->text);
            $offsets[$id] ??= array_fill_keys($this->w->escapesOf($run->text), true);
            foreach ($run->offsets as $at) {
                unset($offsets[$id][$at]);
            }
            foreach ($escaped as $at) {
                $offsets[$id][$at] = true;
            }
            $this->w->escaped[$id] = $run->text;
        }
        foreach ($offsets as $id => $held) {
            ksort($held);
            $this->w->escapes[$id] = array_keys($held);
        }

        return $spelled !== [];
    }

    /**
     * Adds those of `$escapes` the group lacks; false where it lacks none.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Escape> $escapes
     */
    private function escapeMissing(array $escapes): bool
    {
        $held = [];
        $missing = [];
        foreach ($escapes as $escape) {
            $id = spl_object_id($escape->node);
            $held[$id] ??= array_fill_keys($this->w->escapesOf($escape->node), true);
            if (!isset($held[$id][$escape->at])) {
                $held[$id][$escape->at] = true;
                $missing[] = $escape;
            }
        }
        $this->w->roundState()->addEscapes($missing);

        return $missing !== [];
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
