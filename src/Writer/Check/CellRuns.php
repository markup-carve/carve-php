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
        $fixed = $this->fixedSource($node);
        // A collapsed or shortcut reference is written as its key alone.
        if ($fixed === null || !in_array($node->field('refForm'), ['collapsed', 'shortcut'], true)) {
            $last = null;
            foreach ($children as $child) {
                $this->add($child, $last);
                $last = $child;
            }
        }
        preg_match_all('/`+/', $fixed ?? '', $found);
        foreach (array_map(strlen(...), $found[0]) as $size) {
            $this->push(new BacktickRun([$size], [$size], target: true));
        }
    }

    /**
     * The key or target of a link or image, where no escape can stand.
     */
    private function fixedSource(Node $node): ?string
    {
        if ($node->kind !== NodeType::Link && $node->kind !== NodeType::Image) {
            return null;
        }

        return $node->field('refForm') === null ? $node->string('href') ?? $node->string('src') : $node->string('key');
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
        $closes = $this->textRun($before, $start, $length, $this->escaped($before))->closes;

        return [1, $closes[count($closes) - 1] ?? 1];
    }

    private function addText(Node $text): void
    {
        $value = $text->value ?? '';
        $escaped = $this->escaped($text);
        $points = $this->wraps->points[$text->path] ?? [];
        $passed = 0;
        preg_match_all('/`+/', $value, $found, PREG_OFFSET_CAPTURE);
        foreach ($found[0] as [$run, $start]) {
            $passed = $this->wrapUpTo($points, $passed, $start);
            $this->push($this->textRun($text, $start, strlen($run), $escaped));
        }
        $this->wrapUpTo($points, $passed, strlen($value));
        $this->fresh = $this->fresh && $value === '';
    }

    /**
     * @param list<int> $points
     * @param int $passed How many of them are written.
     * @param int $end
     *
     * @return int How many stand up to `$end`.
     */
    private function wrapUpTo(array $points, int $passed, int $end): int
    {
        while (isset($points[$passed]) && $points[$passed] <= $end) {
            $this->fresh = $this->fresh && $points[$passed] === 0;
            $this->wrap();
            $passed++;
        }

        return $passed;
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Check\Node $text
     * @param int $start
     * @param int $length
     * @param array<int, true> $escaped The escaped offsets of the text.
     */
    private function textRun(Node $text, int $start, int $length, array $escaped): BacktickRun
    {
        return (new BacktickRun([], [], $text, range($start, $start + $length - 1)))->spelled($escaped);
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
