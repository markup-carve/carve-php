<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use MarkupCarve\Carve\Generated\WriterDelimiters as Marks;

/**
 * C2-W-125 row one: a round of the kind rescue asks for the last bare `{` in the content of a missing node, whatever
 * follows that brace, so the rounds walk back over the braces of its texts (carve#8675).
 *
 * @internal
 */
final class BraceWalk
{
    /**
     * @var int The rounds in a row that each continue the one before, from which on the walk is foreseen.
     */
    private const FOLLOWED = 2;

    /**
     * @var list<\MarkupCarve\Carve\Writer\Check\Escape>
     */
    private array $last = [];

    private int $followed = 0;

    private int $needed = self::FOLLOWED;

    public function __construct(private readonly WriterState $w)
    {
    }

    /**
     * @param list<\MarkupCarve\Carve\Writer\Check\Escape> $escapes The escapes a round placed; empty ends the walk.
     * @param \MarkupCarve\Carve\Writer\Check\ChainProgression $order
     */
    public function add(array $escapes, ChainProgression $order): void
    {
        $this->followed = $this->follows($escapes, $order) ? $this->followed + 1 : 0;
        $this->last = $escapes;
    }

    /**
     * The coming rounds. A brace belongs to the nearest stream behind it, so no two streams share one. The next call
     * waits twice as long unless `held` is called.
     *
     * @param \MarkupCarve\Carve\Writer\Check\ChainProgression $order
     *
     * @return list<list<\MarkupCarve\Carve\Writer\Check\Escape>>
     */
    public function next(ChainProgression $order): array
    {
        if ($this->followed < $this->needed) {
            return [];
        }
        $this->followed = 0;
        $this->needed *= 2;
        $starts = self::keys($this->last);
        $rounds = [];
        foreach ($this->last as $start) {
            $at = 0;
            foreach ($this->before($start, $order, $starts) as $brace) {
                if (isset($starts[self::key($brace)])) {
                    break;
                }
                $rounds[$at++][] = $brace;
            }
        }

        return array_values($rounds);
    }

    /**
     * A jump over the rounds of `next` stood.
     */
    public function held(): void
    {
        $this->needed = self::FOLLOWED;
    }

    /**
     * Whether each of `escapes` is the brace that stood bare directly before one of the last round.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Escape> $escapes
     * @param \MarkupCarve\Carve\Writer\Check\ChainProgression $order
     */
    private function follows(array $escapes, ChainProgression $order): bool
    {
        if ($escapes === [] || $this->last === []) {
            return false;
        }
        foreach ($escapes as $escape) {
            if (($escape->node->value[$escape->at] ?? '') !== Marks::LBRACE) {
                return false;
            }
        }
        $asked = self::keys($escapes);
        foreach ($this->last as $earlier) {
            foreach ($this->before($earlier, $order, $asked) as $brace) {
                unset($asked[self::key($brace)]);

                break;
            }
        }

        return $asked === [];
    }

    /**
     * The braces before `$from` in text order, the nearest first, that are bare or among `$also`.
     *
     * @param \MarkupCarve\Carve\Writer\Check\Escape $from
     * @param \MarkupCarve\Carve\Writer\Check\ChainProgression $order
     * @param array<string, true> $also
     *
     * @return iterable<\MarkupCarve\Carve\Writer\Check\Escape>
     */
    private function before(Escape $from, ChainProgression $order, array $also): iterable
    {
        $end = $from->at;
        for ($index = $order->index[spl_object_id($from->node)] ?? -1; $index >= 0; $index--) {
            $node = $order->texts[$index];
            for ($at = self::braceBefore($node, $end); $at !== null; $at = self::braceBefore($node, $at)) {
                $brace = new Escape($node, $at);
                if (!$this->w->hasEscape($node, $at) || isset($also[self::key($brace)])) {
                    yield $brace;
                }
            }
            $end = null;
        }
    }

    /**
     * The last `{` before byte `$end` of the text, or of the whole text.
     */
    private static function braceBefore(Node $text, ?int $end): ?int
    {
        $value = $text->value ?? '';
        if ($end === 0) {
            return null;
        }
        $at = strrpos($value, Marks::LBRACE, $end === null ? 0 : $end - 1 - strlen($value));

        return $at === false ? null : $at;
    }

    /**
     * @param list<\MarkupCarve\Carve\Writer\Check\Escape> $escapes
     *
     * @return array<string, true>
     */
    private static function keys(array $escapes): array
    {
        return array_fill_keys(array_map(self::key(...), $escapes), true);
    }

    private static function key(Escape $escape): string
    {
        return spl_object_id($escape->node) . ':' . $escape->at;
    }
}
