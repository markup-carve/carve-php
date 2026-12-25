<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension\View;

use MarkupCarve\Carve\Ast\Node\ListNode;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Json\DeepJson;
use MarkupCarve\Carve\Writer\ReadonlyInput;
use function count;
use function is_array;
use function strlen;

/**
 * The placements of one view: the list of each heading window, what it costs, and the budget left
 * (markup-carve/carve#7241).
 *
 * @internal
 */
final class TocPlacementRun
{
    private const JSON = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;

    /**
     * The list, its cost and its entry count per window.
     *
     * @var array<int, \MarkupCarve\Carve\Extension\View\TocPlan>
     */
    private array $plans = [];

    /**
     * The levels of the top-level headings still open where the walk stands.
     *
     * @var list<int>
     */
    private array $openLevels = [];

    private ViewEdit $edit;

    /**
     * @param list<\MarkupCarve\Carve\Extension\View\TocEntry> $entries
     * @param bool $repeated
     * @param int $budget
     */
    public function __construct(private readonly array $entries, private readonly bool $repeated, private int $budget)
    {
        $this->edit = new ViewEdit();
    }

    public function openLevel(int $level): void
    {
        while ($this->openLevels !== [] && end($this->openLevels) >= $level) {
            array_pop($this->openLevels);
        }
        $this->openLevels[] = $level;
    }

    /**
     * The list of a placement at `$depth`, or null when there is none or the budget is spent.
     *
     * @param array{0: int, 1: int} $window
     * @param int $depth
     * @param int $authored
     *
     * @return \MarkupCarve\Carve\Ast\Node\ListNode|null
     */
    public function listFor(array $window, int $depth, int $authored): ?ListNode
    {
        [$minLevel, $maxLevel] = $window;
        $plan = $this->plans[$minLevel * 10 + $maxLevel] ??= $this->plan($minLevel, $maxLevel);
        $cost = $plan->cost + 2 * (count($this->openLevels) + $depth) * $plan->entries + $authored;
        if ($plan->list === null || $cost > $this->budget) {
            return null;
        }
        $this->budget -= $cost;
        if (!$plan->placed) {
            $plan->placed = true;

            return $plan->list;
        }

        // A view holds each node once, so a later placement of the same window gets a copy.
        return $this->edit->copies([$plan->list])[0];
    }

    private function plan(int $minLevel, int $maxLevel): TocPlan
    {
        $selected = array_values(array_filter(
            $this->entries,
            static fn (TocEntry $e): bool => $e->level >= $minLevel && $e->level <= $maxLevel,
        ));
        $list = (new TocList())->of($selected, false);
        // Positions do not render in the generated list. Six times the JSON length covers HTML entity expansion.
        $cost = $list === null || !$this->repeated ? 0 : $this->simpleListCost($selected, $minLevel) ?? 6 * $this->jsonLength($list) + 512;

        return new TocPlan($list, $cost, count($selected));
    }

    /**
     * @param list<\MarkupCarve\Carve\Extension\View\TocEntry> $entries
     * @param int $minLevel
     */
    private function simpleListCost(array $entries, int $minLevel): ?int
    {
        $cost = 64;
        $previous = 0;
        foreach ($entries as $entry) {
            if (preg_match('/^[A-Za-z0-9_-]*$/', $entry->id) !== 1) {
                return null;
            }
            $text = '';
            foreach ($entry->text as $inline) {
                if (!$this->plainText($inline)) {
                    return null;
                }
                $text .= $inline->value;
            }
            // Link and item tags, one line break, and indentation at this heading's list level.
            $cost += strlen($entry->id) + strlen($text) + 42 + 2 * ($entry->level - $minLevel);
            if ($previous !== 0 && $entry->level > $previous) {
                $cost += 30; // a nested list opens and closes
            }
            $previous = $entry->level;
        }

        return $cost;
    }

    /**
     * @phpstan-assert-if-true \MarkupCarve\Carve\Ast\Node\Text $inline
     */
    private function plainText(object $inline): bool
    {
        return $inline instanceof Text && preg_match('/^[A-Za-z0-9 _]*$/', $inline->value) === 1 && $inline->attrs === null
            && $inline->data === null && $inline->metadata === null && $inline->dir === null && $inline->lang === null;
    }

    /**
     * The bytes of the JSON of the list without positions and segments.
     */
    private function jsonLength(ListNode $list): int
    {
        $value = $this->withoutPositions((new ReadonlyInput(jsonObjects: true))->subtree($list));

        return strlen((string)json_encode($value, self::JSON, DeepJson::DEPTH));
    }

    private function withoutPositions(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        unset($value['pos'], $value['segments']);

        return array_map($this->withoutPositions(...), $value);
    }
}
