<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

/**
 * The letters of a tree with a sign for each construct, and the marks of the constructs by their keys.
 *
 * @internal
 */
final class LiveOrder
{
    /**
     * The first and the number of the characters that stand for constructs.
     *
     * @var int
     */
    private const FIRST_SIGN = 0xE000;

    /**
     * @var int
     */
    private const SIGNS = 0x1900;

    /**
     * In UTF-32, so that each letter and each sign takes four bytes.
     */
    private string $letters = '';

    /**
     * @var array<string, array<\MarkupCarve\Carve\Writer\LiveMark>>
     */
    private array $marks = [];

    /**
     * @var array<\MarkupCarve\Carve\Writer\LiveSlot> The slots beside the children of a node.
     */
    private array $slots = [];

    /**
     * @var array<int, array<array{array<string>, \MarkupCarve\Carve\Writer\LiveConstruct|null}>> The keys and the owner of
     *     each construct since the last letter, by the signs.
     */
    private array $waiting = [];

    /**
     * Adds a construct with one sign for its `$keys`.
     *
     * @param array<string> $keys
     * @param \MarkupCarve\Carve\Writer\LiveConstruct|null $owner
     */
    public function mark(array $keys, ?LiveConstruct $owner = null): void
    {
        // A target and the source of an image have one sign.
        $name = (string)preg_replace('/^(?:target|image) /', '', $keys[0] ?? '');
        $this->waiting[self::FIRST_SIGN + crc32($name) % self::SIGNS][] = [$keys, $owner];
    }

    public function add(string $letters): void
    {
        if ($letters !== '') {
            $this->settle();
            $this->letters .= mb_convert_encoding($letters, 'UTF-32BE', 'UTF-8');
        }
    }

    /**
     * Writes the signs since the last letter in one order: the parse joins the attributes of a node and those behind it.
     */
    public function settle(): void
    {
        ksort($this->waiting);
        foreach ($this->waiting as $sign => $constructs) {
            foreach ($constructs as [$keys, $owner]) {
                foreach ($keys as $key) {
                    $this->marks[$key][] = new LiveMark($this->count(), $owner);
                }
                $this->letters .= pack('N', $sign);
            }
        }
        $this->waiting = [];
    }

    public function addSlot(): LiveSlot
    {
        return $this->slots[] = new LiveSlot();
    }

    public function enterSlot(LiveSlot $slot): void
    {
        $this->settle();
        $slot->enter($this->count());
    }

    public function leaveSlot(LiveSlot $slot): void
    {
        $this->settle();
        $slot->leave($this->count());
    }

    public function letters(): string
    {
        return $this->letters;
    }

    public function count(): int
    {
        return intdiv(strlen($this->letters), 4);
    }

    /**
     * The text from `$start` up to `$end`, without the signs.
     */
    public function textOf(int $start, int $end): string
    {
        $part = mb_convert_encoding(substr($this->letters, 4 * $start, 4 * max(0, $end - $start)), 'UTF-8', 'UTF-32BE');

        return (string)preg_replace('/[\x{E000}-\x{F8FF}]+/u', '', (string)$part);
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
        $from = 0;
        foreach ($lost as [$start, $end]) {
            $order->letters .= substr($this->letters, 4 * $from, 4 * ($start - $from));
            $from = $end;
        }
        $order->letters .= substr($this->letters, 4 * $from);
        foreach ($this->marks as $key => $marks) {
            $order->marks[$key] = $this->marksWithout($marks, $lost);
        }

        return $order;
    }

    /**
     * @return array<array{int, int}> The start and the end of each slot that `$source` lacks, in order and apart.
     */
    private function lostIn(self $source): array
    {
        $kept = [];
        foreach ($this->slots === [] ? [] : $source->slots as $slot) {
            $kept[$source->textOf($slot->start(), $slot->end())] = true;
        }
        $lost = [];
        $last = 0;
        $slots = $this->slots;
        usort($slots, static fn (LiveSlot $a, LiveSlot $b): int => $a->start() <=> $b->start());
        foreach ($slots as $slot) {
            $start = max($slot->start(), $last);
            if ($slot->end() > $start && !isset($kept[$this->textOf($slot->start(), $slot->end())])) {
                $last = $slot->end();
                $lost[] = [$start, $last];
            }
        }

        return $lost;
    }

    /**
     * @param array<\MarkupCarve\Carve\Writer\LiveMark> $marks
     * @param array<array{int, int}> $lost
     *
     * @return array<\MarkupCarve\Carve\Writer\LiveMark>
     */
    private function marksWithout(array $marks, array $lost): array
    {
        $kept = [];
        $passed = 0;
        $next = 0;
        foreach ($marks as $mark) {
            while (isset($lost[$next]) && $lost[$next][1] <= $mark->at) {
                $passed += $lost[$next][1] - $lost[$next][0];
                $next++;
            }
            if (!isset($lost[$next]) || $mark->at < $lost[$next][0]) {
                $kept[] = $mark->before($passed);
            }
        }

        return $kept;
    }
}
