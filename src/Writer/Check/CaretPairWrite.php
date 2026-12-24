<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use MarkupCarve\Carve\Ast\NodeType;

/**
 * C2-W-125 case eight: where Stage B lost a node, the plain rounds first count every link or span text that starts with a
 * caret as one that a note lets form (carve-js `otherModes()`, write-repair-state.ts, `anyCaret` with `rounds`).
 *
 * @internal
 */
final class CaretPairWrite
{
    /**
     * C2-W-133: what the write may charge, as a multiple of the text of the group, or this many characters for a small
     * group. It gives up at the same number of lines as carve-js, whose rounds charge more.
     *
     * @var int
     */
    private const FACTOR = 16;

    /**
     * @var int
     */
    private const FLOOR = 6_200;

    /**
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $fresh The state before the group is written.
     */
    public function __construct(private readonly WriterState $fresh)
    {
    }

    /**
     * The state in which the group reads back, null where it does not.
     *
     * @param \MarkupCarve\Carve\Writer\Check\Node $document
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param bool $first
     */
    public function state(Node $document, array $group, bool $first): ?WriterState
    {
        if (!$this->holdsCaret($group)) {
            return null;
        }
        $shared = $this->fresh->shared;
        $limit = $shared->limit;
        $cap = max($shared->chars, $shared->rewritten) + max(self::FLOOR, self::FACTOR * $this->textLength($group));
        if ($cap > $limit) {
            return null;
        }
        $shared->limit = $cap;
        $w = clone $this->fresh;
        $w->anyCaret = true;
        try {
            $w->passes()->writeGroup($document, $group, $first);

            return $w->lost === [] && !$w->refused() && !$w->exhausted() ? $w : null;
        } finally {
            $w->anyCaret = false;
            $shared->limit = $limit;
        }
    }

    /**
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $nodes
     */
    private function holdsCaret(array $nodes): bool
    {
        foreach ($nodes as $node) {
            if (Compare::leadingCaret($node) || $this->holdsCaret($node->children())) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $nodes
     */
    private function textLength(array $nodes): int
    {
        $length = 0;
        foreach ($nodes as $node) {
            $length += $node->kind === NodeType::Text ? strlen($node->value ?? '') : $this->textLength($node->children());
        }

        return $length;
    }
}
