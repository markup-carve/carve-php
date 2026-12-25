<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

/**
 * What the Stage B pass of a group reads, for `GroupPassMemo`. The key prints the whole group, so it is made only where
 * another group has the same bare form.
 *
 * @internal
 */
final class GroupPlace
{
    private ?string $key = null;

    private bool $made = false;

    /**
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param string $flags Whether the group is written first and holds the first block.
     * @param string $bare The bare form of the group.
     * @param \MarkupCarve\Carve\Writer\Check\GroupSource|null $source The layout and authored source, null where the write
     *   has none.
     * @param bool $readsSources Whether the tree may hold core readings (`CoreSources`).
     */
    public function __construct(
        private readonly array $group,
        private readonly string $flags,
        public readonly string $bare,
        private readonly ?GroupSource $source,
        private readonly bool $readsSources,
    ) {
    }

    /**
     * Equal for groups whose passes read the same; null where the group has no place in the source.
     */
    public function key(): ?string
    {
        if (!$this->made) {
            $this->made = true;
            $source = $this->source === null ? '' : $this->source->print();
            $this->key = $source === null ? null : $this->flags . $source . $this->prints();
        }

        return $this->key;
    }

    private function prints(): string
    {
        $prints = '';
        foreach ($this->group as $node) {
            $prints .= "\0" . $node->print() . ($this->readsSources ? $this->suppliedKinds($node) : '');
        }

        return $prints;
    }

    /**
     * The supplied kinds of the core readings in `$node`, which its print leaves out and the form of a pair depends on.
     */
    private function suppliedKinds(Node $node): string
    {
        // Each node adds its separator, so that the place of a reading counts.
        $out = "\0" . implode(' ', $node->suppliedKinds() ?? []);
        foreach ($node->slotLists() as $list) {
            foreach ($list as $child) {
                $out .= $this->suppliedKinds($child);
            }
        }

        return $out;
    }
}
