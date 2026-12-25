<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use MarkupCarve\Carve\Ast\NodeType;

/**
 * Collects the backtick runs of a table cell by fragment, in the order it is written.
 *
 * @internal
 */
final class CellRuns
{
    /**
     * @var list<\MarkupCarve\Carve\Writer\Check\CellFragment>
     */
    private array $fragments;

    /**
     * Nothing is written behind the last hard break, so a wrap here is the same line end.
     */
    private bool $fresh = false;

    public function __construct(private readonly WriterState $w, private readonly CellWraps $wraps)
    {
        $this->fragments = [new CellFragment(false)];
    }

    /**
     * @return list<\MarkupCarve\Carve\Writer\Check\CellFragment>
     */
    public function of(Node $cell): array
    {
        $this->add($cell);

        // A hard break at the end of a cell writes no line.
        return $this->fresh ? array_slice($this->fragments, 0, -1) : $this->fragments;
    }

    private function add(Node $node, ?Node $before = null): void
    {
        if ($node->kind !== NodeType::Text && isset($this->wraps->points[$node->path])) {
            $this->wrap();
        }
        $children = $node->children();
        if ($node->kind === NodeType::HardBreak) {
            $this->start(true);
        } elseif ($node->kind === NodeType::Text) {
            $this->addText($node);
        } elseif (in_array($node->kind, [NodeType::Code, NodeType::Math, NodeType::LiteralInline, NodeType::RawInline], true)) {
            preg_match_all('/`+/', $this->w->text->codeSpan($node->value ?? ''), $found);
            $closes = array_map(strlen(...), $found[0]);
            foreach ($this->gluedLengths($node, $before) as $size) {
                $closes[] = $size + ($closes[0] ?? 0);
            }
            $this->push(new BacktickRun($closes));
        } elseif ($children === []) {
            $this->fresh = false;
        }
        $last = null;
        foreach ($children as $child) {
            $this->add($child, $last);
            $last = $child;
        }
        if (($node->kind === NodeType::Link || $node->kind === NodeType::Image) && $node->field('refForm') === null) {
            preg_match_all('/`+/', $node->string('href') ?? $node->string('src') ?? '', $found);
            foreach (array_map(strlen(...), $found[0]) as $size) {
                $this->push(new BacktickRun([$size], [$size], target: true));
            }
        }
    }

    /**
     * The backticks behind the last backslash of a text, now and with its last run escaped: they join the delimiter
     * behind it. A `$` or `!` stands before the delimiter of math and of a literal.
     *
     * @return list<int>
     */
    private function gluedLengths(Node $node, ?Node $before): array
    {
        if ($before?->kind !== NodeType::Text || ($node->kind !== NodeType::Code && $node->kind !== NodeType::RawInline)) {
            return [];
        }
        $value = $before->value ?? '';
        $start = strlen(rtrim($value, '`'));
        $length = strlen($value) - $start;
        if ($length === 0) {
            return [];
        }
        $closes = BacktickRun::ofText($before, $start, $length, $this->escaped($before))->closes;

        return [1, $closes[count($closes) - 1] ?? 1];
    }

    private function addText(Node $text): void
    {
        $value = $text->value ?? '';
        $escaped = $this->escaped($text);
        $points = $this->wraps->points[$text->path] ?? [];
        preg_match_all('/`+/', $value, $found, PREG_OFFSET_CAPTURE);
        foreach ($found[0] as [$run, $start]) {
            $points = $this->wrapUpTo($points, $start);
            $this->push(BacktickRun::ofText($text, $start, strlen($run), $escaped));
        }
        $this->wrapUpTo($points, strlen($value));
        $this->fresh = $this->fresh && $value === '';
    }

    /**
     * @param list<int> $points
     * @param int $end
     *
     * @return list<int> The points behind `$end`.
     */
    private function wrapUpTo(array $points, int $end): array
    {
        while ($points !== [] && $points[0] <= $end) {
            $point = array_shift($points);
            $this->fresh = $this->fresh && $point === 0;
            $this->wrap();
        }

        return $points;
    }

    /**
     * @return array<int, true>
     */
    private function escaped(Node $text): array
    {
        return array_fill_keys($this->w->escapesOf($text), true);
    }

    private function push(BacktickRun $run): void
    {
        $this->fresh = false;
        $this->fragments[count($this->fragments) - 1]->runs[] = $run;
    }

    private function wrap(): void
    {
        if (!$this->fresh) {
            $this->start(false);
        }
        $this->fresh = false;
    }

    private function start(bool $broken): void
    {
        $this->fragments[] = new CellFragment($broken);
        $this->fresh = $broken;
    }
}
