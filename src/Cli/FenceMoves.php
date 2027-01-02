<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Cli;

use MarkupCarve\Carve\Diagnostics\ByteRange;

/**
 * C2-T-049: the fence fixes after which the source reads as the same tree, apart from the attributes they move to their
 * code blocks.
 *
 * @internal
 */
final class FenceMoves
{
    /**
     * The rounds that may each respell or leave out single fixes. After them all that are left stay as written.
     *
     * @var int
     */
    private const ROUNDS = 8;

    public function __construct(private readonly string $source)
    {
    }

    /**
     * @param list<\MarkupCarve\Carve\Cli\FixEdit> $edits In source order.
     *
     * @return array{list<\MarkupCarve\Carve\Cli\FixEdit>, list<\MarkupCarve\Carve\Diagnostics\ByteRange>} The edits that
     *     hold, and a place in the finding of each other one.
     */
    public function holding(array $edits): array
    {
        $before = new FenceTree($this->source);
        $left = [];
        for ($round = 0; $edits !== []; $round++) {
            $after = new FenceTree($this->applied($edits));
            $expected = [];
            foreach ($edits as $edit) {
                $expected[$edit->fence->block ?? -1] = $edit->fence->parts ?? [];
            }
            $differing = $before->differences($after, $expected);
            if ($differing === []) {
                break;
            }
            $failed = $round < self::ROUNDS ? $this->failing($edits, $after, $differing) : $edits;
            foreach ($failed as $at => $edit) {
                $other = $round < self::ROUNDS ? $edit->fence?->other : null;
                if ($edit->fence !== null && $other !== null) {
                    $move = new FenceMove($edit->fence->block, $edit->fence->parts);
                    $edits[$at] = new FixEdit($edit->start, $edit->end, $other, $edit->code, $edit->site, $move);
                } else {
                    $left[] = new ByteRange($edit->end - 1, $edit->end);
                    unset($edits[$at]);
                }
            }
            $edits = array_values($edits);
        }

        return [$edits, $left];
    }

    /**
     * @param list<\MarkupCarve\Carve\Cli\FixEdit> $edits
     */
    private function applied(array $edits): string
    {
        $parts = [];
        $at = 0;
        foreach ($edits as $edit) {
            $parts[] = substr($this->source, $at, $edit->start - $at) . $edit->text;
            $at = $edit->end;
        }

        return implode('', $parts) . substr($this->source, $at);
    }

    /**
     * The edits to write in another way: those whose block misses an attribute, or else those that can explain a difference.
     *
     * @param list<\MarkupCarve\Carve\Cli\FixEdit> $edits
     * @param \MarkupCarve\Carve\Cli\FenceTree $after
     * @param list<array{int, int}> $differing
     *
     * @return array<int, \MarkupCarve\Carve\Cli\FixEdit>
     */
    private function failing(array $edits, FenceTree $after, array $differing): array
    {
        $blocks = $after->codeBlocks();
        $unheld = [];
        $shift = $next = 0;
        $block = null;
        foreach ($edits as $index => $edit) {
            $shift += strlen($edit->text) - ($edit->end - $edit->start);
            $at = $edit->end + $shift - 1;
            for (; isset($blocks[$next]) && $blocks[$next][0] <= $at; $next++) {
                $block = $blocks[$next];
            }
            if ($block === null || $block[1] <= $at || array_diff($edit->fence->parts ?? [], $block[2]) !== []) {
                $unheld[$index] = $edit;
            }
        }
        if ($unheld !== []) {
            return $unheld;
        }
        $near = $this->near($edits, $differing);
        $apart = array_filter($near, static fn (FixEdit $edit): bool => preg_match('/^[ \t>]*\r?\n/', $edit->text) === 1);

        return $apart !== [] ? $apart : ($near !== [] ? $near : $edits);
    }

    /**
     * The edits in a range that differs.
     *
     * @param list<\MarkupCarve\Carve\Cli\FixEdit> $edits
     * @param list<array{int, int}> $ranges
     *
     * @return array<int, \MarkupCarve\Carve\Cli\FixEdit>
     */
    private function near(array $edits, array $ranges): array
    {
        sort($ranges);
        $near = [];
        $next = $end = 0;
        foreach ($edits as $index => $edit) {
            for (; isset($ranges[$next]) && $ranges[$next][0] < $edit->end; $next++) {
                $end = max($end, $ranges[$next][1]);
            }
            if ($edit->end <= $end) {
                $near[$index] = $edit;
            }
        }

        return $near;
    }
}
