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
     * punctuation, or a sign as part of a text, and the other changes fewer nodes. The step is optional, so a spent budget
     * (C2-W-133) refuses nothing.
     *
     * @param \MarkupCarve\Carve\Writer\Check\Node $document
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param bool $first
     */
    public function takeNearest(Node $document, array $group, bool $first): void
    {
        $w = $this->w;
        [$nearest, $w->nearest] = [$w->nearest, null];
        if ($nearest === null || $nearest->lines === $w->lines || $w->lossLog === [] || $w->refused() || !$this->roomForRetry()) {
            return;
        }
        $written = new NodeCounts($group);
        $settled = $this->readCounts($first && !$w->blankFirst);
        if (!$written->mayGainSign($settled) && !$written->mayLoseSign($settled)) {
            return;
        }
        $saved = $this->save();
        [$log, $lost, $keys] = [$w->lossLog, $w->lost, $w->lostKeys];
        $this->restore($nearest);
        $lead = $first && !$w->blankFirst;
        // One round: the fallback has escaped every text that does not read back, and what the comparison asks for beyond
        // that comes from the loss that no spelling avoids.
        if (
            $this->escapedForm($document, $group, $lead, 1)
            && $written->isNearer($this->readCounts($lead), $settled)
        ) {
            // The reports in `$log` are about the settled read, so that one tells which texts had moved.
            $this->keepLosses($log, $this->besideReadTexts($group, $settled));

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
     * A comparison that stops at another loss does not see every field and node, so a loss reported before stays reported
     * where no sign can have moved it: that of a field, and that of an inline beside texts that all read back.
     *
     * @param list<array{\MarkupCarve\Carve\Writer\Check\Node, string|null}> $before
     * @param array<int, true> $unmoved The inlines beside such texts, by id.
     */
    private function keepLosses(array $before, array $unmoved): void
    {
        foreach ($before as [$node, $field]) {
            if (($field !== null && $field !== 'value') || isset($unmoved[spl_object_id($node)])) {
                $this->w->lose($node, $field);
            }
        }
    }

    /**
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param \MarkupCarve\Carve\Writer\Check\NodeCounts $read
     *
     * @return array<int, true>
     */
    private function besideReadTexts(array $group, NodeCounts $read): array
    {
        $unmoved = [];
        while (($node = array_pop($group)) !== null) {
            $children = $node->children();
            if (Compare::isInlineParent($node) && $read->holdsTexts($children)) {
                foreach ($children as $child) {
                    $unmoved[spl_object_id($child)] = true;
                }
            }
            array_push($group, ...$children);
        }

        return $unmoved;
    }
}
