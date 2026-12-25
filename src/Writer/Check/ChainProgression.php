<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use MarkupCarve\Carve\Ast\NodeType;

/**
 * carve#7184: the escapes a chain of single-escape rounds asks for next, where its last steps repeat with a fixed
 * shift (carve-js `write-chain-progression.ts`).
 *
 * @internal
 */
final class ChainProgression
{
    /**
     * @var int
     */
    private const MAX_PERIOD = 4;

    /**
     * @param \MarkupCarve\Carve\Writer\Check\Node|null $head
     * @param int $length
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $texts
     * @param array<int, int> $index Text node object id => position in `$texts`.
     */
    private function __construct(
        public readonly ?Node $head,
        public readonly int $length,
        public readonly array $texts,
        public readonly array $index,
    ) {
    }

    /**
     * The text nodes of a group in source order, kept while the group is the same.
     *
     * @param self|null $order
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     */
    public static function textOrder(?self $order, array $group): self
    {
        if ($order !== null && $order->head === ($group[0] ?? null) && $order->length === count($group)) {
            return $order;
        }
        $texts = [];
        $collect = static function (array $nodes) use (&$collect, &$texts): void {
            foreach ($nodes as $node) {
                if ($node instanceof Node && $node->kind === NodeType::Text) {
                    $texts[] = $node;
                }
                $slots = $node->slotLists();
                if (isset($slots['title'])) {
                    $title = $slots['title'];
                    unset($slots['title']);
                    $slots = ['title' => $title] + $slots;
                }
                foreach ($slots as $children) {
                    $collect($children);
                }
            }
        };
        $collect($group);
        $index = [];
        foreach ($texts as $at => $text) {
            $index[spl_object_id($text)] = $at;
        }

        return new self($group[0] ?? null, count($group), $texts, $index);
    }

    /**
     * Where the last steps of `trail` repeat with a period of up to four, each position in that period moves by the
     * same text-node and character shift over two whole periods. Return the escapes that continue those shifts, in
     * order, up to the first that is not the same unescaped character as the step it continues.
     *
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param self $order
     * @param list<\MarkupCarve\Carve\Writer\Check\Escape> $trail
     *
     * @return list<\MarkupCarve\Carve\Writer\Check\Escape>|null
     */
    public static function progression(WriterState $w, self $order, array $trail): ?array
    {
        $places = $order->places($trail);
        $period = $order->periodOf($places);
        $shifts = $period === null ? null : self::shiftOver($places, $period);

        return $period === null || $shifts === null ? null : self::continued($w, $order, $places, $period, $shifts);
    }

    /**
     * The period `progression` continues `trail` with: every step so many places further belongs to the same
     * progression.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Escape> $trail
     */
    public function period(array $trail): ?int
    {
        return $this->periodOf($this->places($trail));
    }

    /**
     * The text node and character of each step, or none where a step is in no text of the group.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Escape> $trail
     *
     * @return list<array{int, int}>
     */
    private function places(array $trail): array
    {
        $places = [];
        foreach ($trail as $escape) {
            $index = $this->index[spl_object_id($escape->node)] ?? null;
            if ($index === null) {
                return [];
            }
            $places[] = [$index, $escape->at];
        }

        return $places;
    }

    /**
     * @param list<array{int, int}> $places
     */
    private function periodOf(array $places): ?int
    {
        $steps = count($places);
        for ($period = 1; $period <= self::MAX_PERIOD && 3 * $period <= $steps; $period++) {
            if (self::shiftOver($places, $period) !== null) {
                return $period;
            }
        }

        return null;
    }

    /**
     * @param list<array{int, int}> $places
     * @param int $period
     *
     * @return list<array{int, int}>|null
     */
    private static function shiftOver(array $places, int $period): ?array
    {
        $start = count($places) - $period;
        $shifts = [];
        for ($slot = 0; $slot < $period; $slot++) {
            $here = $places[$start + $slot];
            $prior = $places[$start + $slot - $period];
            $shift = [$here[0] - $prior[0], $here[1] - $prior[1]];
            if ($shift[0] === 0 && $shift[1] === 0) {
                return null;
            }
            $shifts[] = $shift;
        }
        for ($slot = 0; $slot < $period; $slot++) {
            $here = $places[$start + $slot - $period];
            $prior = $places[$start + $slot - 2 * $period];
            if ($here[0] - $prior[0] !== $shifts[$slot][0] || $here[1] - $prior[1] !== $shifts[$slot][1]) {
                return null;
            }
        }

        return $shifts;
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param self $order
     * @param list<array{int, int}> $places
     * @param int $period
     * @param list<array{int, int}> $shifts
     *
     * @return list<\MarkupCarve\Carve\Writer\Check\Escape>|null
     */
    private static function continued(WriterState $w, self $order, array $places, int $period, array $shifts): ?array
    {
        $next = [];
        $taken = [];
        foreach ($places as [$index, $at]) {
            $taken[$index . '.' . $at] = true;
        }
        for (;;) {
            [$index, $at] = $places[count($places) - $period];
            $shift = $shifts[count($next) % $period];
            $node = $order->texts[$index + $shift[0]] ?? null;
            $offset = $at + $shift[1];
            if ($node === null || $offset < 0) {
                break;
            }
            $value = $node->value ?? '';
            $key = ($index + $shift[0]) . '.' . $offset;
            if (
                $offset >= strlen($value) || $value[$offset] !== ($order->texts[$index]->value ?? '')[$at]
                || in_array($offset, $w->escapesOf($node), true) || isset($taken[$key])
            ) {
                break;
            }
            $taken[$key] = true;
            $places[] = [$index + $shift[0], $offset];
            $next[] = new Escape($node, $offset);
        }

        return $next !== [] ? $next : null;
    }
}
