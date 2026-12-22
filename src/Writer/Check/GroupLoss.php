<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

/**
 * A loss of a group pass by its place in the group, so that it names the same node of an equal group.
 *
 * @internal
 */
final class GroupLoss
{
    private function __construct(
        private readonly int $block,
        private readonly string $below,
        public readonly ?string $field,
    ) {
    }

    /**
     * The loss of `node`, or null where the group does not hold that node.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param \MarkupCarve\Carve\Writer\Check\Node $node
     * @param string|null $field
     */
    public static function of(array $group, Node $node, ?string $field): ?self
    {
        foreach ($group as $at => $block) {
            if ($block->find($node->path) === $node) {
                return new self($at, substr($node->path, strlen($block->path)), $field);
            }
        }

        return null;
    }

    /**
     * The node at this place of `group`.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     */
    public function in(array $group): ?Node
    {
        $block = $group[$this->block] ?? null;

        return $block?->find($block->path . $this->below);
    }
}
