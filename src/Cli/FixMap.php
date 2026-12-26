<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Cli;

use MarkupCarve\Carve\Diagnostics\ByteRange;

/**
 * Where an offset of a source stands after the edits of one pass, none of which meets another.
 *
 * @internal
 */
final class FixMap
{
    /**
     * @var list<int>
     */
    private array $starts = [];

    /**
     * @var list<int>
     */
    private array $ends = [];

    /**
     * The shift behind the first n edits.
     *
     * @var non-empty-list<int>
     */
    private array $shifts = [0];

    /**
     * @param string $source
     * @param list<\MarkupCarve\Carve\Cli\FixEdit> $edits In source order.
     */
    public function __construct(string $source, array $edits)
    {
        foreach ($edits as $edit) {
            $old = substr($source, $edit->start, $edit->end - $edit->start);
            [$oldStart, $newStart, $length] = $this->keptPart($old, $edit);
            if ($length === 0) {
                $this->add($edit->start, $edit->end, strlen($edit->text));

                continue;
            }
            $this->add($edit->start, $edit->start + $oldStart, $newStart);
            $this->add($edit->start + $oldStart + $length, $edit->end, strlen($edit->text) - $newStart - $length);
        }
    }

    /**
     * The offset before anything inserted at it.
     */
    public function before(int $offset): int
    {
        return $offset + $this->shifts[min($this->count($this->starts, $offset - 1), $this->count($this->ends, $offset))];
    }

    /**
     * The offset after anything inserted at it.
     */
    public function after(int $offset): int
    {
        return $offset + $this->shifts[$this->count($this->ends, $offset)];
    }

    /**
     * The offset lies within a replaced text, so it has no place of its own afterwards.
     */
    public function replaces(int $offset): bool
    {
        return ($this->ends[$this->count($this->starts, $offset - 1) - 1] ?? 0) > $offset;
    }

    /**
     * The region afterwards, or null where an edit replaced text around one of its ends.
     */
    public function region(ByteRange $region): ?ByteRange
    {
        if ($this->replaces($region->startOffset) || $this->replaces($region->endOffset)) {
            return null;
        }

        return new ByteRange($this->before($region->startOffset), $this->before($region->endOffset));
    }

    /**
     * The text an edit keeps between its delimiters: its start in the old and in the new text, and its length.
     *
     * @return array{int, int, int}
     */
    private function keptPart(string $old, FixEdit $edit): array
    {
        if ($edit->code === 'deprecated-semantic-name-form') {
            $from = (int)strpos($old, '[');
            $to = (int)strpos($edit->text, '[');

            return [$from, $to, strspn(substr($old, $from) ^ substr($edit->text, $to), "\0")];
        }
        $content = substr($old, 1, -1);
        $margin = strlen($edit->text) - strlen($content);
        if ($content === '' || $margin < 0 || substr($edit->text, intdiv($margin, 2), strlen($content)) !== $content) {
            return [0, 0, 0];
        }

        return [1, intdiv($margin, 2), strlen($content)];
    }

    private function add(int $start, int $end, int $length): void
    {
        $this->starts[] = $start;
        $this->ends[] = $end;
        $this->shifts[] = $this->shifts[count($this->shifts) - 1] + $length - ($end - $start);
    }

    /**
     * How many of the sorted offsets are at most `$last`.
     *
     * @param list<int> $offsets
     * @param int $last
     */
    private function count(array $offsets, int $last): int
    {
        $low = 0;
        $high = count($offsets);
        while ($low < $high) {
            $middle = intdiv($low + $high, 2);
            if ($offsets[$middle] <= $last) {
                $low = $middle + 1;
            } else {
                $high = $middle;
            }
        }

        return $low;
    }
}
