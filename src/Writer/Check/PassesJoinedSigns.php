<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use Closure;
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
    private const RETRY_ROOM = 32;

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
        if ($w->refused() || !$this->losesSign() || !$this->roomForRetry()) {
            return;
        }
        // An escape that the last round asked for is not written yet.
        $heads = (new JoinedSigns())->repairs(self::groupNodes($group));
        if ($heads === []) {
            return;
        }
        $this->takeFewerLosses($document, $group, $first, self::MAX_JOINED_SIGN_ROUNDS, function () use ($heads): void {
            $this->w->roundState()->addEscapes($heads);
        });
    }

    /**
     * Writes the group with the escapes that `$change` places and keeps that form where it reports fewer losses.
     *
     * @param \MarkupCarve\Carve\Writer\Check\Node $document
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param bool $first
     * @param int $rounds
     * @param \Closure(): void $change
     * @param bool $keepsShape Whether the form may not lose more nodes than the first one, however few fields it loses.
     * @param bool $whole Whether the form may lose nothing at all.
     */
    private function takeFewerLosses(
        Node $document,
        array $group,
        bool $first,
        int $rounds,
        Closure $change,
        bool $keepsShape = false,
        bool $whole = false,
    ): bool {
        $w = $this->w;
        $saved = $this->save();
        [$log, $lost, $keys] = [$w->lossLog, $w->lost, $w->lostKeys];
        $change();
        $written = $this->escapedForm($document, $group, $first && !$w->blankFirst, $rounds);
        if (
            $written && $this->countedLosses($w->lossLog) < ($whole ? 1 : $this->countedLosses($log))
            && (!$keepsShape || $this->lostNodes($w->lossLog) <= $this->lostNodes($log))
        ) {
            return true;
        }
        $this->restore($saved);
        [$w->lossLog, $w->lost, $w->lostKeys] = [$log, $lost, $keys];

        return false;
    }

    /**
     * @param array<array{\MarkupCarve\Carve\Writer\Check\Node, string|null}> $log
     */
    private function lostNodes(array $log): int
    {
        $count = 0;
        foreach ($log as [, $field]) {
            $count += $field === null ? 1 : 0;
        }

        return $count;
    }

    /**
     * The losses but those of a carriage return at a line end, which no spelling keeps.
     *
     * @param array<array{\MarkupCarve\Carve\Writer\Check\Node, string|null}> $log
     */
    private function countedLosses(array $log): int
    {
        $count = 0;
        foreach ($log as [$node, $field]) {
            // The glyph and the source of a sign are lost with its kind.
            $ofSign = $field === 'glyph' || $field === 'source';
            $count += $ofSign || ($field === 'value' && str_ends_with($node->value ?? '', "\r")) ? 0 : 1;
        }

        return $count;
    }

    /**
     * Whether the limit of the repair (C2-W-133) leaves room for every round of an optional repair, so that one does not spend it.
     */
    private function roomForRetry(): bool
    {
        $shared = $this->w->shared;
        $size = strlen($this->stageBSource(false));

        return max($shared->chars, $shared->rewritten) + self::RETRY_ROOM * $size <= $shared->limit;
    }

    /**
     * Whether a sign is lost, or the text that a sign took the end of.
     */
    private function losesSign(): bool
    {
        foreach ($this->w->lossLog as [$node]) {
            if (in_array($node->kind, [NodeType::SmartPunctuation, NodeType::Text], true)) {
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
     * @param int $rounds
     */
    private function escapedForm(Node $document, array $group, bool $lead, int $rounds): bool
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
            if ($round < $rounds && $this->addRequested($group, $check)) {
                continue;
            }
            $this->reportStageBLosses($group, $check->losses, $check, 0);

            return true;
        }
    }
}
