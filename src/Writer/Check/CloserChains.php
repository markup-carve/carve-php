<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Generated\WriterDelimiters as Marks;
use MarkupCarve\Carve\Generated\WriterInline as Atom;

/**
 * C2-W-088 (carve#8014, carve#8031): the braced closers one repeated round of the kind rescue escapes. Behind an
 * escaped `m}`, each later `m}` in its owner's direct text children ends that node early once the one before it is
 * escaped, so one round takes the chain up to the first unescaped `{m`, across text children (carve-js#6507).
 *
 * @internal
 */
final class CloserChains
{
    private readonly Compare $compare;

    /**
     * @var array<int, \MarkupCarve\Carve\Writer\Check\Node> The direct inline owner of each text, by text node id.
     */
    private array $owners = [];

    /**
     * @param \MarkupCarve\Carve\Writer\Check\Check $failed
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     */
    public function __construct(private readonly Check $failed, private readonly array $group)
    {
        $this->compare = $failed->compare();
    }

    /**
     * @return list<\MarkupCarve\Carve\Writer\Check\Escape>
     */
    public function later(): array
    {
        $this->owners = $this->textOwners();
        $closers = [];
        foreach ($this->failed->closers as $closer) {
            $closers[spl_object_id($closer->node)][$closer->at] = true;
        }
        $owned = [];
        $unowned = [];
        foreach ([...$this->failed->closers, ...$this->failed->escapes] as $escape) {
            $value = $escape->node->value ?? '';
            $mark = $value[$escape->at] ?? '';
            if (
                ($value[$escape->at + 1] ?? '') !== Marks::RBRACE || $mark === Atom::CLOSE
                || !in_array($mark, Compare::CLOSING_MARKS, true)
            ) {
                continue;
            }
            $id = spl_object_id($escape->node);
            $owner = $this->owners[$id] ?? null;
            if ($owner !== null && (Compare::CLOSING_MARKS[$owner->type] ?? null) === $mark) {
                $owned[spl_object_id($owner)][$mark][$id][] = $escape->at;
            } elseif (isset($closers[$id][$escape->at])) {
                $unowned[$id][$mark][] = [$escape->node, $escape->at];
            }
        }
        $later = [];
        foreach ($owned as $byMark) {
            foreach ($byMark as $mark => $starts) {
                $this->walkChildren($this->owners[array_key_first($starts)], (string)$mark, $starts, $later);
            }
        }
        foreach ($unowned as $byMark) {
            foreach ($byMark as $mark => $found) {
                $this->walk($found[0][0], (string)$mark, array_column($found, 1), false, $later);
            }
        }

        return $later;
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Check\Node $owner
     * @param string $mark
     * @param array<int, list<int>> $starts
     * @param list<\MarkupCarve\Carve\Writer\Check\Escape> $later
     */
    private function walkChildren(Node $owner, string $mark, array $starts, array &$later): void
    {
        $active = false;
        foreach ($owner->children() as $child) {
            if ($child->kind !== NodeType::Text) {
                continue;
            }
            $offsets = $starts[spl_object_id($child)] ?? [];
            if (!$active && $offsets === []) {
                continue;
            }
            $active = $this->walk($child, $mark, $offsets, $active, $later);
        }
    }

    /**
     * Walks the chains of one mark in one text; true where the last chain runs to the end of the text.
     *
     * @param \MarkupCarve\Carve\Writer\Check\Node $text
     * @param string $mark
     * @param list<int> $starts
     * @param bool $active
     * @param list<\MarkupCarve\Carve\Writer\Check\Escape> $later
     */
    private function walk(Node $text, string $mark, array $starts, bool $active, array &$later): bool
    {
        sort($starts);
        $length = strlen($text->value ?? '');
        $reach = $active ? $this->scan($text, $mark, 0, $later) : -1;
        foreach ($starts as $at) {
            if ($at + 2 > $reach) {
                $reach = $this->scan($text, $mark, $at + 2, $later);
            }
        }

        return $reach === $length;
    }

    /**
     * Escapes the closers from `from` on up to the first unescaped `{m`; returns where the scan stopped.
     *
     * @param \MarkupCarve\Carve\Writer\Check\Node $text
     * @param string $mark
     * @param int $from
     * @param list<\MarkupCarve\Carve\Writer\Check\Escape> $later
     */
    private function scan(Node $text, string $mark, int $from, array &$later): int
    {
        $value = $text->value ?? '';
        $stop = strlen($value);
        for ($k = strpos($value, Marks::LBRACE . $mark, $from); $k !== false; $k = strpos($value, Marks::LBRACE . $mark, $k + 1)) {
            if (!$this->compare->isEscaped($text, $k)) {
                $stop = $k;

                break;
            }
        }
        for ($k = strpos($value, $mark . '}', $from); $k !== false && $k < $stop; $k = strpos($value, $mark . '}', $k + 2)) {
            if (!$this->compare->isEscaped($text, $k)) {
                $later[] = new Escape($text, $k);
            }
        }

        return $stop;
    }

    /**
     * The direct owners of the texts of the group, excluding texts inside nested inline siblings.
     *
     * @return array<int, \MarkupCarve\Carve\Writer\Check\Node>
     */
    private function textOwners(): array
    {
        $owners = [];
        $pending = $this->group;
        while (($node = array_pop($pending)) !== null) {
            foreach ($node->slotLists() as $children) {
                foreach ($children as $child) {
                    if ($child->kind === NodeType::Text) {
                        $owners[spl_object_id($child)] = $node;
                    } else {
                        $pending[] = $child;
                    }
                }
            }
        }

        return $owners;
    }
}
