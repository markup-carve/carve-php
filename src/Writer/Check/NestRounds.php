<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use MarkupCarve\Carve\Generated\WriterDelimiters as Marks;

/**
 * The escapes the kind rescue asks for round by round, where each round asks for those of the next deeper level of a
 * nest: the last rounds, and the rounds that would continue them.
 *
 * @internal
 */
final class NestRounds
{
    /**
     * @var int The rounds `ChainProgression` reads a shift from.
     */
    private const READ_ROUNDS = 3;

    /**
     * @var list<list<\MarkupCarve\Carve\Writer\Check\Escape>>
     */
    private array $trail = [];

    private ?ChainProgression $order = null;

    private readonly BraceWalk $braces;

    /**
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     */
    public function __construct(private readonly WriterState $w, private readonly array $group)
    {
        $this->braces = new BraceWalk();
    }

    /**
     * Notes the escapes a round added; a round that changed something else too ends the trail.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Escape> $escapes
     * @param bool $pure
     * @param array<int, \MarkupCarve\Carve\Writer\Check\BraceStream> $streams The brace streams of the escapes by object id.
     */
    public function add(array $escapes, bool $pure, array $streams = []): void
    {
        $this->braces->add($pure ? $escapes : [], $streams);
        if (!$pure || ($this->trail !== [] && count($this->trail[0]) !== count($escapes))) {
            $this->trail = [];
        }
        if ($pure) {
            $this->trail[] = $escapes;
            $this->trail = array_slice($this->trail, -self::READ_ROUNDS);
        }
    }

    /**
     * The rounds that continue the last ones, or none. The trail starts anew, so a wrong guess is not repeated at once.
     *
     * @param \MarkupCarve\Carve\Writer\Check\InlineWalks|null $walks
     *
     * @return list<list<\MarkupCarve\Carve\Writer\Check\Escape>>
     */
    public function next(?InlineWalks $walks = null): array
    {
        $walk = $this->braces->next(new Compare(new Check($this->w)));
        if ($walk !== []) {
            $this->trail = [];

            return $walk;
        }
        $size = count($this->trail[0] ?? []);
        if ($size === 0 || count($this->trail) < self::READ_ROUNDS) {
            return [];
        }
        $this->order ??= ChainProgression::textOrder(null, $this->group);
        $index = $this->order->index;
        $steps = [];
        foreach ($this->trail as $round) {
            usort($round, static fn (Escape $a, Escape $b): int => [$index[spl_object_id($a->node)] ?? -1, $a->at]
                <=> [$index[spl_object_id($b->node)] ?? -1, $b->at]);
            array_push($steps, ...$round);
        }
        $this->trail = [];
        $next = array_chunk(ChainProgression::progression($this->w, $this->order, $steps) ?? [], $size);
        if ($next !== [] && count($next[count($next) - 1]) < $size) {
            array_pop($next);
        }

        $next = $this->sameBraces($next, $steps);

        return $walks?->alike($steps, $next) ?? $next;
    }

    /**
     * The rounds before the first one with a brace of a sort the trail does not hold (see `BraceWalk::next`).
     *
     * @param list<list<\MarkupCarve\Carve\Writer\Check\Escape>> $next
     * @param list<\MarkupCarve\Carve\Writer\Check\Escape> $steps
     *
     * @return list<list<\MarkupCarve\Carve\Writer\Check\Escape>>
     */
    private function sameBraces(array $next, array $steps): array
    {
        $sorts = [];
        foreach ($steps as $step) {
            $sorts[$step->behind()] = true;
        }
        foreach ($next as $at => $round) {
            foreach ($round as $escape) {
                if (($escape->node->value ?? '')[$escape->at] === Marks::LBRACE && !isset($sorts[$escape->behind()])) {
                    return array_slice($next, 0, $at);
                }
            }
        }

        return $next;
    }

    /**
     * A jump over the rounds of `next` stood.
     */
    public function held(): void
    {
        $this->braces->held();
    }
}
