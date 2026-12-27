<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use MarkupCarve\Carve\Ast\NodeType;

/**
 * How a read group differs from the written one, by the number of its equal nodes.
 *
 * @internal
 */
final class NodeCounts
{
    /**
     * @var array<string, int> The nodes by type and value. Texts side by side count as the one that they read back as.
     */
    private array $nodes = [];

    /**
     * @var array<string, int> The signs of smart punctuation outside tables, by kind. `TableRepair` escapes the texts of a
     *   table on its own.
     */
    private array $signs = [];

    /**
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     */
    public function __construct(array $group)
    {
        $pending = [[$group, false]];
        while (($item = array_pop($pending)) !== null) {
            [$nodes, $inTable] = $item;
            $this->countSlot($nodes, $inTable);
            foreach ($nodes as $node) {
                foreach ($node->slotLists() as $children) {
                    $pending[] = [$children, $inTable || $node->kind === NodeType::Table];
                }
            }
        }
    }

    /**
     * Whether `$read` holds more signs of one kind.
     */
    public function gainsSign(self $read): bool
    {
        foreach ($read->signs as $sign => $count) {
            if ($count > ($this->signs[$sign] ?? 0)) {
                return true;
            }
        }

        return false;
    }

    /**
     * How many nodes `$read` misses or adds.
     */
    public function changes(self $read): int
    {
        $changes = 0;
        foreach (array_keys($this->nodes + $read->nodes) as $key) {
            $changes += abs(($this->nodes[$key] ?? 0) - ($read->nodes[$key] ?? 0));
        }

        return $changes;
    }

    /**
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $nodes
     * @param bool $inTable
     */
    private function countSlot(array $nodes, bool $inTable): void
    {
        $text = '';
        foreach ($nodes as $node) {
            if ($node->kind === NodeType::Text) {
                $text .= $node->value;

                continue;
            }
            $this->countText($text);
            $text = '';
            $sign = $node->kind === NodeType::SmartPunctuation ? (string)$node->string('kind') : null;
            $this->count($node->type . "\0" . ($sign ?? $node->value));
            if ($sign !== null && !$inTable) {
                $this->signs[$sign] = ($this->signs[$sign] ?? 0) + 1;
            }
        }
        $this->countText($text);
    }

    /**
     * C2-W-016: no spelling keeps a CR at a line end.
     */
    private function countText(string $text): void
    {
        $text = rtrim($text, "\r");
        if ($text !== '') {
            $this->count(NodeType::Text->value . "\0" . $text);
        }
    }

    private function count(string $key): void
    {
        $this->nodes[$key] = ($this->nodes[$key] ?? 0) + 1;
    }
}
