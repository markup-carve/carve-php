<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Generated\Tables;

/**
 * How a read group differs from the written one, by the number of its equal nodes.
 *
 * @internal
 */
final class NodeCounts
{
    /**
     * @var array<string, int> The nodes but the texts, by type and value.
     */
    private array $nodes = [];

    /**
     * @var array<array-key, int> The texts by value. Those side by side count as the one that they read back as.
     */
    private array $texts = [];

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
     * Whether a text can read back as a sign in `$read`: it holds more signs of one kind, or it holds a sign and misses a
     * text, as another sign of that kind can be lost.
     */
    public function mayGainSign(self $read): bool
    {
        foreach ($read->signs as $sign => $count) {
            if ($count > ($this->signs[$sign] ?? 0)) {
                return true;
            }
        }
        if ($read->signs === []) {
            return false;
        }
        foreach ($this->texts as $key => $count) {
            if ($count > ($read->texts[$key] ?? 0)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a sign can read back as part of a text in `$read`: it holds fewer signs of one kind, and their source in a
     * text of its own. A quote joins no run of characters, and `restoreLostQuotes()` looks after it.
     */
    public function mayLoseSign(self $read): bool
    {
        foreach ($this->signs as $sign => $count) {
            $source = Tables::SMART_SOURCES[$sign] ?? null;
            $isLost = $source !== null && strlen($source) > 1 && $count > ($read->signs[$sign] ?? 0);
            if ($isLost && $read->inTextsBeyond($this, $source) > 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether `$read` misses or adds fewer nodes than `$other`. A sign that a text reads back as can stand in for a lost one
     * of its kind, so of two reads that are as near without their signs, the one without such signs is nearer.
     */
    public function isNearer(self $read, self $other): bool
    {
        [$signs, $changes] = $this->changes($read);
        [$otherSigns, $otherChanges] = $this->changes($other);

        return $signs + $changes < $otherSigns + $otherChanges
            || ($changes <= $otherChanges && $this->dropsFalseSigns($read, $other));
    }

    /**
     * Whether `$read` lacks signs of `$other` that came from texts. All are of one kind, as a written sign lost beside a false
     * one is mostly of another, and the texts that `$other` breaks lack the source of each.
     */
    private function dropsFalseSigns(self $read, self $other): bool
    {
        $dropped = null;
        foreach ($read->signs + $other->signs as $sign => $_) {
            $fewer = ($other->signs[$sign] ?? 0) - ($read->signs[$sign] ?? 0);
            if ($fewer < 0 || ($fewer > 0 && $dropped !== null)) {
                return false;
            }
            if ($fewer > 0) {
                $dropped = $sign;
            }
        }
        $source = Tables::SMART_SOURCES[$dropped ?? ''] ?? null;
        if ($source === null) {
            return false;
        }
        $fewer = ($other->signs[$dropped] ?? 0) - ($read->signs[$dropped] ?? 0);

        return $fewer <= $this->inTextsBeyond($other, $source) - $other->inTextsBeyond($this, $source);
    }

    /**
     * How often `$source` stands in the texts that `$other` holds fewer of.
     */
    private function inTextsBeyond(self $other, string $source): int
    {
        $count = 0;
        foreach ($this->texts as $text => $times) {
            $count += max(0, $times - ($other->texts[$text] ?? 0)) * substr_count((string)$text, $source);
        }

        return $count;
    }

    /**
     * How many signs, and how many other nodes, `$read` misses or adds.
     *
     * @return array{int, int}
     */
    private function changes(self $read): array
    {
        $isSign = static fn (string $key): bool => str_starts_with($key, NodeType::SmartPunctuation->value . "\0");
        $signs = $this->differences(
            array_filter($this->nodes, $isSign, ARRAY_FILTER_USE_KEY),
            array_filter($read->nodes, $isSign, ARRAY_FILTER_USE_KEY),
        );
        $all = $this->differences($this->nodes, $read->nodes) + $this->differences($this->texts, $read->texts);

        return [$signs, $all - $signs];
    }

    /**
     * @param array<array-key, int> $written
     * @param array<array-key, int> $read
     */
    private function differences(array $written, array $read): int
    {
        $count = 0;
        foreach (array_keys($written + $read) as $key) {
            $count += abs(($written[$key] ?? 0) - ($read[$key] ?? 0));
        }

        return $count;
    }

    /**
     * Whether every text of the inline slot `$nodes` is here.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $nodes
     */
    public function holdsTexts(array $nodes): bool
    {
        foreach ($this->textRuns($nodes) as $text) {
            if (!isset($this->texts[$text])) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $nodes
     * @param bool $inTable
     */
    private function countSlot(array $nodes, bool $inTable): void
    {
        foreach ($this->textRuns($nodes) as $text) {
            $this->texts[$text] = ($this->texts[$text] ?? 0) + 1;
        }
        foreach ($nodes as $node) {
            if ($node->kind === NodeType::Text) {
                continue;
            }
            $sign = $node->kind === NodeType::SmartPunctuation ? (string)$node->string('kind') : null;
            $key = $node->type . "\0" . ($sign ?? $node->value);
            $this->nodes[$key] = ($this->nodes[$key] ?? 0) + 1;
            if ($sign !== null && !$inTable) {
                $this->signs[$sign] = ($this->signs[$sign] ?? 0) + 1;
            }
        }
    }

    /**
     * The texts of a slot as they read back: joined, and without a CR at the end, which no spelling keeps (C2-W-016).
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $nodes
     *
     * @return list<string>
     */
    private function textRuns(array $nodes): array
    {
        $runs = [''];
        foreach ($nodes as $node) {
            if ($node->kind === NodeType::Text) {
                $runs[count($runs) - 1] .= $node->value;
            } elseif ($runs[count($runs) - 1] !== '') {
                $runs[] = '';
            }
        }

        return array_values(array_filter(
            array_map(static fn (string $text): string => rtrim($text, "\r"), $runs),
            static fn (string $text): bool => $text !== '',
        ));
    }
}
