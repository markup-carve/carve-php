<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Json;

use MarkupCarve\Carve\Block\OwnLines;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Resolve\PlainText;
use function is_array;

/**
 * Gives the engine form of a typed parse the own lines of its captioned blocks (C2-H-062), which the engine parse
 * records on the node itself.
 *
 * @internal
 */
final readonly class EngineOwnStarts
{
    /**
     * @var array<string, int>
     */
    private array $starts;

    public function __construct(OwnLines $ownLines)
    {
        $this->starts = $ownLines->starts();
    }

    public function apply(Node $node): void
    {
        if ($this->starts === []) {
            return;
        }
        $this->visit($node);
    }

    private function visit(Node $node): void
    {
        if (isset($node->f['caption'])) {
            $node->ownStart = $this->starts[$node->start . ':' . $node->end] ?? $node->ownStart;
        }
        // A claimed block keeps the captioned block in its fallback or a slot.
        $lists = [$node->children ?? [], PlainText::nodes($node->f['fallback'] ?? null)];
        $slots = $node->f['slots'] ?? null;
        foreach (is_array($slots) ? $slots : [] as $slot) {
            $lists[] = PlainText::nodes($slot);
        }
        foreach ($lists as $list) {
            foreach ($list as $child) {
                $this->visit($child);
            }
        }
    }
}
