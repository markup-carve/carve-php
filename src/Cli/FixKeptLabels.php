<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Cli;

use MarkupCarve\Carve\Diagnostics\ByteRange;

/**
 * The labels that stay as they are. Keeping one keeps the labels of the references written inside it.
 *
 * @internal
 */
final class FixKeptLabels
{
    /**
     * @var int
     */
    private const MAX_EDGE = 64;

    /**
     * @var array<string, list<\MarkupCarve\Carve\Diagnostics\ByteRange>>
     */
    private array $labels = [];

    /**
     * @var array<string, true>
     */
    private array $groups = [];

    /**
     * Labels and headings that would take a reference over, by their start.
     *
     * @var array<int, \MarkupCarve\Carve\Diagnostics\ByteRange>
     */
    private array $takers = [];

    /**
     * How many bytes are kept on each side of a use, by its label.
     *
     * @var array<int, array{label: \MarkupCarve\Carve\Diagnostics\ByteRange, width: int}>
     */
    private array $edges = [];

    private int $widened = 0;

    public function __construct(private readonly FixReferences $references)
    {
        $targets = $references->targets();
        foreach ($references->uses as $use) {
            $this->labels[$use->group] ??= isset($targets[$use->group]) ? [$targets[$use->group]] : [];
            if ($use->label !== null) {
                $this->labels[$use->group][] = $use->label;
            }
        }
    }

    /**
     * Whether any of the text was not kept before. A lost use keeps its label, then the one that took it over, then more
     * of the text around it; one in a link starts with the label of that link.
     *
     * @param list<\MarkupCarve\Carve\Cli\FixLostUse> $lost
     */
    public function add(array $lost): bool
    {
        $before = $this->size();
        $groups = $this->groups;
        $takers = $this->takers;
        foreach ($lost as $use) {
            $newTaker = $use->taker !== null && !isset($takers[$use->taker->startOffset]);
            if (!isset($groups[$use->group]) && !($newTaker && $use->inLink)) {
                $this->addGroup($use->group);
            } elseif ($newTaker) {
                $this->addTaker($use->taker);
            } elseif ($use->label !== null) {
                $this->widen($use->label);
            }
        }

        return $this->size() > $before;
    }

    public function addAll(): bool
    {
        $before = $this->size();
        foreach (array_keys($this->labels) as $group) {
            $this->addGroup((string)$group);
        }
        foreach ($this->references->anchors() as $anchor) {
            $this->takers[$anchor->startOffset] = $anchor;
        }

        return $this->size() > $before;
    }

    public function text(string $source): FixKeptText
    {
        $edges = [];
        foreach ($this->edges as ['label' => $label, 'width' => $width]) {
            $start = max(0, $label->startOffset - $width);
            $before = substr($source, $start, $label->startOffset - $start);
            $break = strrpos($before, "\n");
            $edges[] = new ByteRange(
                $break === false ? $start : $start + $break + 1,
                $label->endOffset + strcspn($source, "\n", $label->endOffset, $width),
            );
        }

        return new FixKeptText(array_merge(
            array_values($this->takers),
            $edges,
            ...array_values(array_intersect_key($this->labels, $this->groups)),
        ));
    }

    private function size(): int
    {
        return count($this->groups) + count($this->takers) + $this->widened;
    }

    private function widen(ByteRange $label): void
    {
        $width = ($this->edges[$label->startOffset]['width'] ?? 0) * 4 ?: 1;
        if ($width <= self::MAX_EDGE) {
            $this->edges[$label->startOffset] = ['label' => $label, 'width' => $width];
            $this->widened++;
        }
    }

    private function addTaker(ByteRange $taker): void
    {
        if (isset($this->takers[$taker->startOffset])) {
            return;
        }
        $this->takers[$taker->startOffset] = $taker;
        foreach ($this->groupsWithin($taker) as $group) {
            $this->addGroup($group);
        }
    }

    private function addGroup(string $first): void
    {
        $pending = [$first];
        while ($pending !== []) {
            $group = array_pop($pending);
            if (isset($this->groups[$group])) {
                continue;
            }
            $this->groups[$group] = true;
            foreach ($this->labels[$group] ?? [] as $label) {
                array_push($pending, ...$this->groupsWithin($label));
            }
        }
    }

    /**
     * The groups not kept yet of the references that start in a label.
     *
     * @return list<string>
     */
    private function groupsWithin(ByteRange $label): array
    {
        $uses = $this->references->uses;
        $low = 0;
        $high = count($uses);
        while ($low < $high) {
            $middle = intdiv($low + $high, 2);
            if ($this->start($uses[$middle]) < $label->startOffset) {
                $low = $middle + 1;
            } else {
                $high = $middle;
            }
        }
        $groups = [];
        for ($at = $low; isset($uses[$at]) && $this->start($uses[$at]) < $label->endOffset; $at++) {
            if (!isset($this->groups[$uses[$at]->group])) {
                $groups[] = $uses[$at]->group;
            }
        }

        return $groups;
    }

    private function start(FixUse $use): int
    {
        return is_int($use->at) ? $use->at : PHP_INT_MAX;
    }
}
