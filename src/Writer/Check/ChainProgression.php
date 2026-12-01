<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

/**
 * carve#7184: the escapes a chain of single-escape rounds asks for next, where its last steps repeat with a fixed
 * shift (carve-js `write-chain-progression.ts`).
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
                if ($node->type === 'text') {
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
     * Where the last steps of `trail` repeat with a period of up to four, each step `period` steps after another
     * shifted by the same number of later text nodes and characters over two whole periods, the escapes that continue
     * that shift, in order, up to the first that is not the same unescaped character as the step it continues.
     *
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param self $order
     * @param list<\MarkupCarve\Carve\Writer\Check\Escape> $trail
     *
     * @return list<\MarkupCarve\Carve\Writer\Check\Escape>|null
     */
    public static function progression(WriterState $w, self $order, array $trail): ?array
    {
        $places = [];
        foreach ($trail as $escape) {
            $index = $order->index[spl_object_id($escape->node)] ?? null;
            if ($index === null) {
                return null;
            }
            $places[] = [$index, $escape->at];
        }
        $steps = count($places);
        for ($period = 1; $period <= self::MAX_PERIOD && 3 * $period <= $steps; $period++) {
            $shift = self::shiftOver($places, $period);
            if ($shift !== null) {
                return self::continued($w, $order, $places, $period, $shift);
            }
        }

        return null;
    }

    /**
     * @param list<array{int, int}> $places
     * @param int $period
     *
     * @return array{int, int}|null
     */
    private static function shiftOver(array $places, int $period): ?array
    {
        $last = count($places) - 1;
        $texts = $places[$last][0] - $places[$last - $period][0];
        $chars = $places[$last][1] - $places[$last - $period][1];
        // Within one text node the rounds do not keep a fixed step: a run of brackets skips one near its end.
        if ($texts <= 0) {
            return null;
        }
        for ($k = count($places) - 2 * $period; $k < $last; $k++) {
            if ($places[$k][0] - $places[$k - $period][0] !== $texts || $places[$k][1] - $places[$k - $period][1] !== $chars) {
                return null;
            }
        }

        return [$texts, $chars];
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param self $order
     * @param list<array{int, int}> $places
     * @param int $period
     * @param array{int, int} $shift
     *
     * @return list<\MarkupCarve\Carve\Writer\Check\Escape>|null
     */
    private static function continued(WriterState $w, self $order, array $places, int $period, array $shift): ?array
    {
        $next = [];
        $taken = [];
        foreach ($places as [$index, $at]) {
            $taken[$index . '.' . $at] = true;
        }
        for (;;) {
            [$index, $at] = $places[count($places) - $period];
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
