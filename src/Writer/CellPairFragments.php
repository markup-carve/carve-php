<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

/**
 * C2-B-223. Each fragment of a continued cell is a separate pair scan. Only the outer ends touch siblings.
 *
 * @internal
 */
final class CellPairFragments
{
    /**
     * @var array<string, array<int>>
     */
    private readonly array $points;

    public function __construct(State $state)
    {
        // C2-L-035. Only the points accepted by the table writer split the group's pair scans.
        $this->points = $state->wrapPoints;
    }

    public function size(): int
    {
        return count($this->points, COUNT_RECURSIVE);
    }

    /**
     * @return array<int, bool>|null Null for an ordinary, unwrapped text.
     */
    public function openers(RunEntry $text, string $before, string $after): ?array
    {
        $points = $this->points[$text->path] ?? null;
        if ($points === null) {
            return null;
        }
        sort($points);
        $length = strlen($text->value);
        $marks = [];
        $from = 0;
        $written = 0;
        $quotes = new QuotedBraceCursor();
        foreach ([...$points, $length + 1] as $point) {
            if ($point < $from || $point > $length + 1) {
                continue;
            }
            $size = max(0, $point - 1 - $from);
            $value = substr($text->value, $from, $size);
            $escaped = [];
            for ($i = 0; $i < $size; $i++) {
                if (isset($text->escaped[$from + $i])) {
                    $escaped[$i] = $text->escaped[$from + $i];
                }
            }
            $out = substr($text->out, $written, $size + array_sum($escaped));
            $right = $point > $length ? $after : '';
            $requests = Text::pairOpeners($out, $escaped, $value, -1, $before, $right);
            ksort($requests);
            foreach ($requests as $offset => $on) {
                if (!$quotes->contains($text->value, $from + $offset)) {
                    $marks[$from + $offset] = $on;
                }
            }
            $before = '';
            $written += strlen($out) + (int)($size + $from < $point);
            $from = $point;
        }

        return $marks;
    }
}
