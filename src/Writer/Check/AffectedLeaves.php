<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

/**
 * The leaf blocks of a group that hold a lost node or stand below one (carve-js write-plan-group.ts `affectedLeaves`).
 * Only those take an authored fallback (C2-W-088, `settleLosses`).
 *
 * @internal
 */
final class AffectedLeaves
{
    public function __construct(private readonly WriterState $w)
    {
    }

    /**
     * Whether a leaf block of `group` holds a lost node or stands below one.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     */
    public function any(array $group): bool
    {
        $slots = new KindSlots();
        $pending = [];
        foreach (array_reverse($group) as $node) {
            $pending[] = [$node, false];
        }
        while (($item = array_pop($pending)) !== null) {
            [$node, $below] = $item;
            $inside = $below || $this->w->isLost($node);
            foreach ($slots->inlineLists($node) as $list) {
                if ($inside || $this->holdsLoss($list)) {
                    return true;
                }
            }
            $caption = $slots->caption($node);
            if ($caption !== null) {
                $pending[] = [$caption, $inside];
            }
            if (Compare::isInlineParent($node)) {
                continue;
            }
            foreach (array_reverse($node->children()) as $child) {
                $pending[] = [$child, $inside];
            }
        }

        return false;
    }

    /**
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $pending
     */
    private function holdsLoss(array $pending): bool
    {
        while (($node = array_pop($pending)) !== null) {
            if ($this->w->isLost($node)) {
                return true;
            }
            array_push($pending, ...$node->children());
        }

        return false;
    }
}
