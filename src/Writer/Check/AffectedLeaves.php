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
     * C2-W-088: a leaf block whose authored source can stand in for its spelling.
     */
    public function isLeaf(Node $block): bool
    {
        return isset(self::AUTHORED_LEAVES[$block->type]);
    }

    /**
     * Whether a leaf block of `group` holds a lost node or stands below one.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     */
    public function any(array $group): bool
    {
        return $this->in($group, true) !== [];
    }

    /**
     * The leaf blocks of `group` that hold a lost node or stand below one, by object id.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param bool $one Whether the first one is enough.
     *
     * @return array<int, true>
     */
    public function in(array $group, bool $one = false): array
    {
        $found = [];
        $pending = [];
        foreach (array_reverse($group) as $node) {
            $pending[] = [$node, false];
        }
        while (($item = array_pop($pending)) !== null) {
            [$node, $below] = $item;
            $inside = $below || $this->w->isLost($node);
            if ($this->isLeaf($node)) {
                if ($inside || $this->holdsLoss($node)) {
                    $found[spl_object_id($node)] = true;
                    if ($one) {
                        break;
                    }
                }

                continue;
            }
            foreach (array_reverse($node->children()) as $child) {
                $pending[] = [$child, $inside];
            }
        }

        return $found;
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
