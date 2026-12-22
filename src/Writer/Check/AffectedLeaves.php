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
    /**
     * @var array<string, true>
     */
    private const AUTHORED_LEAVES = [
        'paragraph' => true,
        'heading' => true,
        'definition_term' => true,
        'cell_paragraph' => true,
    ];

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
        $pending = [];
        foreach (array_reverse($group) as $node) {
            $pending[] = [$node, false];
        }
        while (($item = array_pop($pending)) !== null) {
            [$node, $below] = $item;
            $inside = $below || $this->w->isLost($node);
            if (isset(self::AUTHORED_LEAVES[$node->type])) {
                if ($inside || $this->holdsLoss($node)) {
                    return true;
                }

                continue;
            }
            foreach (array_reverse($node->children()) as $child) {
                $pending[] = [$child, $inside];
            }
        }

        return false;
    }

    private function holdsLoss(Node $block): bool
    {
        $pending = [$block];
        while (($node = array_pop($pending)) !== null) {
            if ($this->w->isLost($node)) {
                return true;
            }
            array_push($pending, ...$node->children());
        }

        return false;
    }
}
