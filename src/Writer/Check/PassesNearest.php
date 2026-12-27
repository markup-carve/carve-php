<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

/**
 * C2-W-117: a loss that every spelling has keeps the group from reading back, but it is no reason to give up the escapes
 * of the texts beside it.
 *
 * @internal
 */
trait PassesNearest
{
    /**
     * Takes the spelling of the failed plain fallback where a text of the settled one reads back as a sign of smart
     * punctuation and the other changes fewer nodes. The step is optional, so a spent budget (C2-W-133) refuses nothing.
     *
     * @param \MarkupCarve\Carve\Writer\Check\Node $document
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param bool $first
     */
    public function takeNearest(Node $document, array $group, bool $first): void
    {
        $w = $this->w;
        [$nearest, $w->nearest] = [$w->nearest, null];
        if ($nearest === null || $w->lossLog === [] || $w->refused() || !$this->roomForRetry()) {
            return;
        }
        $written = new NodeCounts($group);
        $settled = $this->readCounts($first && !$w->blankFirst);
        if (!$written->gainsSign($settled)) {
            return;
        }
        $saved = $this->save();
        [$log, $lost, $keys] = [$w->lossLog, $w->lost, $w->lostKeys];
        $this->restore($nearest);
        $lead = $first && !$w->blankFirst;
        if (
            $this->escapedForm($document, $group, $lead, self::MAX_JOINED_SIGN_ROUNDS)
            && $written->changes($this->readCounts($lead)) < $written->changes($settled)
        ) {
            $this->keepFieldLosses($log);

            return;
        }
        $this->restore($saved);
        [$w->lossLog, $w->lost, $w->lostKeys] = [$log, $lost, $keys];
    }

    private function readCounts(bool $lead): NodeCounts
    {
        return new NodeCounts(Compare::parseChunk($this->w, $this->stageBSource($lead))->children());
    }

    /**
     * A comparison that stops at another loss does not see every field, so a field reported before stays reported. The
     * value of a text is left out: the sign itself can be what moved it.
     *
     * @param list<array{\MarkupCarve\Carve\Writer\Check\Node, string|null}> $before
     */
    private function keepFieldLosses(array $before): void
    {
        foreach ($before as [$node, $field]) {
            if ($field !== null && $field !== 'value') {
                $this->w->lose($node, $field);
            }
        }
    }
}
