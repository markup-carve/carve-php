<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

/**
 * The letters of a tree, and between them the attributes, raw formats and targets of nodes and those that texts only spell.
 *
 * @internal
 */
final class LiveOrder
{
    /**
     * How many letters behind a slot tell it from another one.
     *
     * @var int
     */
    private const REST = 16;

    /**
     * In UTF-32, so that each letter takes four bytes.
     */
    private string $letters = '';

    /**
     * @var array<string, array<\MarkupCarve\Carve\Writer\LiveMark>>
     */
    private array $marks = [];

    private int $markCount = 0;

    /**
     * @var array<\MarkupCarve\Carve\Writer\LiveSlot> The slots beside the children of a node.
     */
    private array $slots = [];

    /**
     * Marks a construct of the node of `$owner`, or of a text.
     */
    public function mark(string $key, ?LiveConstruct $owner = null): void
    {
        $this->marks[$key][] = new LiveMark($this->count(), $this->markCount++, $owner);
    }

    public function add(string $letters): void
    {
        $this->letters .= mb_convert_encoding($letters, 'UTF-32BE', 'UTF-8');
    }

    public function addSlot(bool $isReported): LiveSlot
    {
        return $this->slots[] = new LiveSlot($isReported);
    }

    public function enterSlot(LiveSlot $slot): void
    {
        $slot->enter($this->count(), $this->markCount);
    }

    public function leaveSlot(LiveSlot $slot): void
    {
        $slot->leave($this->count(), $this->markCount);
    }

    public function letters(): string
    {
        return $this->letters;
    }

    public function count(): int
    {
        return intdiv(strlen($this->letters), 4);
    }

    public function textOf(int $start, int $end): string
    {
        return (string)mb_convert_encoding(substr($this->letters, 4 * $start, 4 * max(0, $end - $start)), 'UTF-8', 'UTF-32BE');
    }

    /**
     * @return array<\MarkupCarve\Carve\Writer\LiveMark>
     */
    public function of(string $key): array
    {
        return $this->marks[$key] ?? [];
    }

    public function isSpelled(string $key): bool
    {
        foreach ($this->of($key) as $mark) {
            if ($mark->owner === null) {
                return true;
            }
        }

        return false;
    }

    /**
     * The order without each slot that `$source` lacks: what a lost title spells is no text of the source.
     */
    public function keptIn(self $source): self
    {
        $lost = $this->lostIn($source);
        if ($lost === []) {
            return $this;
        }
        $order = new self();
        $lostMarks = [];
        $places = [];
        $from = 0;
        foreach ($lost as $slot) {
            for ($index = $slot->first(); $index < $slot->last(); $index++) {
                $lostMarks[$index] = true;
            }
            for ($at = $from; $at <= $slot->start(); $at++) {
                $places[$at] = $order->count() + $at - $from;
            }
            $order->letters .= substr($this->letters, 4 * $from, 4 * max(0, $slot->start() - $from));
            $from = max($from, $slot->end());
        }
        for ($at = $from; $at <= $this->count(); $at++) {
            $places[$at] = $order->count() + $at - $from;
        }
        $order->letters .= substr($this->letters, 4 * $from);
        foreach ($this->marks as $key => $marks) {
            foreach ($marks as $mark) {
                if (!isset($lostMarks[$mark->index])) {
                    $order->marks[$key][] = $mark->moved($places[$mark->at] ?? 0);
                }
            }
        }

        return $order;
    }

    /**
     * @return array<\MarkupCarve\Carve\Writer\LiveSlot> The slots that `$source` lacks, in order.
     */
    private function lostIn(self $source): array
    {
        $isReported = static fn (LiveSlot $slot): bool => $slot->isReported;
        $reported = array_filter($this->slots, $isReported);
        if ($reported === []) {
            return [];
        }
        // Of two slots with the same letters, the one without a report is the one in the source.
        $left = [...array_diff_key($this->slots, $reported), ...$reported];
        $found = $source->slots;
        // Two slots can have the same letters, so those behind them are compared too.
        foreach ([self::REST, 0] as $rest) {
            $texts = [];
            foreach ($found as $slot) {
                $texts[$source->slotText($slot, $rest)][] = $slot;
            }
            $passed = [];
            foreach ($left as $index => $slot) {
                $text = $this->slotText($slot, $rest);
                $at = $passed[$text] ?? 0;
                if (isset($texts[$text][$at])) {
                    $passed[$text] = $at + 1;
                    unset($left[$index]);
                }
            }
            $found = [];
            foreach ($texts as $text => $slots) {
                array_push($found, ...array_slice($slots, $passed[$text] ?? 0));
            }
        }
        $left = array_filter($left, $isReported);
        usort($left, static fn (LiveSlot $a, LiveSlot $b): int => $a->start() <=> $b->start());

        return $left;
    }

    private function slotText(LiveSlot $slot, int $rest): string
    {
        return $this->textOf($slot->start(), $slot->end()) . ' ' . $this->textOf($slot->end(), $slot->end() + $rest);
    }
}
