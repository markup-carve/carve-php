<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use MarkupCarve\Carve\Ast\NodeType;

/**
 * C2-W-117: the losses of a group whose smart signs the text before them joins, where another loss keeps the group from
 * reading back.
 *
 * @internal
 */
trait PassesJoinedSigns
{
    /**
     * The backslashes of the signs, and the round for the text run that the first of them leaves on its own.
     *
     * @var int
     */
    private const MAX_JOINED_SIGN_ROUNDS = 4;

    /**
     * The sizes of the group that the probes and rounds can parse.
     *
     * @var int
     */
    private const JOINED_SIGN_ROOM = 32;

    /**
     * The form with those signs escaped replaces the current one where it reports fewer losses. It is optional, so a
     * spent budget (C2-W-133) refuses nothing.
     *
     * @param \MarkupCarve\Carve\Writer\Check\Node $document
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param bool $first
     */
    public function spellJoinedSigns(Node $document, array $group, bool $first): void
    {
        $w = $this->w;
        if ($w->refused() || !$this->losesSign() || !$this->roomForJoinedSigns()) {
            return;
        }
        $heads = array_values(array_filter(
            (new JoinedSigns($w))->repairs(self::groupNodes($group)),
            static fn (Escape $escape): bool => !$w->hasEscape($escape->node, $escape->at),
        ));
        if ($heads === []) {
            return;
        }
        $saved = $this->save();
        [$log, $lost, $keys] = [$w->lossLog, $w->lost, $w->lostKeys];
        $w->roundState()->addEscapes($heads);
        if ($this->escapedForm($document, $group, $first && !$w->blankFirst) && count($w->lossLog) < count($log)) {
            return;
        }
        $this->restore($saved);
        [$w->lossLog, $w->lost, $w->lostKeys] = [$log, $lost, $keys];
    }

    /**
     * Whether the limit of the repair (C2-W-133) leaves room for every round, so this repair does not spend it.
     */
    private function roomForJoinedSigns(): bool
    {
        $shared = $this->w->shared;
        $size = strlen($this->stageBSource(false));

        return max($shared->chars, $shared->rewritten) + self::JOINED_SIGN_ROOM * $size <= $shared->limit;
    }

    private function losesSign(): bool
    {
        foreach ($this->w->lossLog as [$node]) {
            if ($node->kind === NodeType::SmartPunctuation) {
                return true;
            }
        }

        return false;
    }

    /**
     * Writes the group and reports its losses; false where the budget is spent.
     *
     * @param \MarkupCarve\Carve\Writer\Check\Node $document
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param bool $lead
     */
    private function escapedForm(Node $document, array $group, bool $lead): bool
    {
        $w = $this->w;
        for ($round = 1;; $round++) {
            [$w->lossLog, $w->lost, $w->lostKeys] = [[], [], []];
            $this->rewrite($group);
            if ($w->exhausted()) {
                return false;
            }
            $check = $this->stageBCompare($document, $group, $lead);
            if ($check->readsBack) {
                return true;
            }
            if ($round < self::MAX_JOINED_SIGN_ROUNDS && $this->addRequested($group, $check)) {
                continue;
            }
            $this->reportStageBLosses($group, $check->losses, $check, 0);

            return true;
        }
    }
}
