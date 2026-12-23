<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use MarkupCarve\Carve\Generated\WriterInline as Atom;

/**
 * C2-I-089, C2-W-125 case eight: the repair of a collapsed caret label, which forms only while the text note before it
 * stays pending.
 *
 * @internal
 */
trait PassesStageBNotes
{
    /**
     * Rounds that can each expose one more opener of the label before the reference.
     *
     * @var int
     */
    private const MAX_NOTE_ROUNDS = 4;

    /**
     * C2-W-133: what the note rounds may charge, as a multiple of the pass before them, and the least room they need.
     *
     * @var int
     */
    private const NOTE_RETRY_FACTOR = 8;

    /**
     * @var int
     */
    private const NOTE_RETRY_ROOM = 20_000;

    /**
     * @var string
     */
    private const CODE_SPAN = '/(?<!`)(`++).*?(?<!`)\1(?!`)/s';

    /**
     * Writes a group again whose every other form lost a node. The state is a fresh one of the group, and `$spent` is
     * what the pass before charged. True where the group reads back.
     *
     * @param \MarkupCarve\Carve\Writer\Check\Node $document
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param bool $first
     * @param int $spent
     */
    public function pendingNoteRetry(Node $document, array $group, bool $first, int $spent): bool
    {
        $shared = $this->w->shared;
        $room = $shared->limit - max($shared->chars, $shared->rewritten);
        if ($room < self::NOTE_RETRY_ROOM + self::NOTE_RETRY_FACTOR * $spent || !$this->holdsCaretLabel($group)) {
            return false;
        }
        $this->w->noteRounds = true;
        $this->writeGroup($document, $group, $first);
        $this->w->noteRounds = false;

        return $this->w->lost === [] && !$this->w->exhausted();
    }

    /**
     * The openers a failed fallback reports take their escapes beside a bare `^[`, and each frees a closer that needs
     * one too. Refuses the group where no round reads back.
     *
     * @param \MarkupCarve\Carve\Writer\Check\Node $document
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param bool $first
     * @param \MarkupCarve\Carve\Writer\Check\Check $check
     */
    private function settlePendingNote(Node $document, array $group, bool $first, Check $check): void
    {
        $labels = $this->collapsedReferenceTexts($group);
        $lead = $first && !$this->w->blankFirst;
        for ($round = 0; $round < self::MAX_NOTE_ROUNDS; $round++) {
            $asked = array_values(array_filter(
                $check->escapes,
                fn (Escape $escape): bool => !isset($labels[spl_object_id($escape->node)])
                    && !$this->w->hasEscape($escape->node, $escape->at) && !$this->opensNote($escape),
            ));
            if ($asked === []) {
                break;
            }
            $this->w->roundState()->addEscapes($asked);
            $this->closeFreedNotes($group, $asked);
            $this->rewrite($group);
            if (!$this->withinBudget($group)) {
                return;
            }
            $check = $this->stageBCompare($document, $group, $lead);
            if ($check->readsBack) {
                $this->finishStageBLint($group, $lead);

                return;
            }
        }
        $this->w->refuse($group[0]);
    }

    /**
     * An escaped opener leaves its closer to a pending text note.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param list<\MarkupCarve\Carve\Writer\Check\Escape> $reported
     */
    private function closeFreedNotes(array $group, array $reported): void
    {
        foreach ($reported as $escape) {
            if (($escape->node->value[$escape->at] ?? '') === Atom::OPEN) {
                $this->w->roundState()->addEscapes(Notes::earlyTextNoteClosers($this->w, $group, true));

                return;
            }
        }
    }

    /**
     * An escape in the text of a collapsed reference changes its key; that of a closer only where the key holds it
     * bare behind its opener (C2-W-075). A pending note reads the caret of the label bare.
     */
    private function changesLabelKey(Escape $escape, string $key): bool
    {
        $char = $escape->node->value[$escape->at] ?? '';

        return $char === Atom::OPEN || ($char === Atom::CLOSE && $this->pairsClosers($key))
            || ($this->w->noteRounds && $escape->at === 0 && $char === Atom::CARET);
    }

    /**
     * Whether `$key` holds closers and each of them is bare behind an opener, so the label can hold them bare. A bracket
     * in a code span is no bracket of the label.
     */
    private function pairsClosers(string $key): bool
    {
        if (!str_contains($key, Atom::CLOSE) || str_contains($key, Atom::ESCAPE . Atom::CLOSE)) {
            return false;
        }
        $key = (string)preg_replace(self::CODE_SPAN, '', $key);
        $open = 0;
        foreach (str_split($key) as $char) {
            $open += match ($char) {
                Atom::OPEN => 1,
                Atom::CLOSE => -1,
                default => 0,
            };
            if ($open < 0) {
                return false;
            }
        }

        return true;
    }

    private function opensNote(Escape $escape): bool
    {
        return $escape->at > 0 && substr($escape->node->value ?? '', $escape->at - 1, 2) === Atom::NOTE;
    }

    /**
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     */
    private function holdsCaretLabel(array $group): bool
    {
        $labels = $this->collapsedReferenceTexts($group);
        foreach ($labels === [] ? [] : self::groupNodes($group) as $node) {
            if (isset($labels[spl_object_id($node)]) && str_starts_with($node->value ?? '', Atom::CARET)) {
                return true;
            }
        }

        return false;
    }
}
