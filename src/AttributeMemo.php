<?php

declare(strict_types=1);

namespace MarkupCarve\Carve;

/**
 * Failure spans for one scan of one source. A nested bare assignment inside an unquoted value
 * reaches the same delimiter (C2-I-032), then reads the same remaining parts as the outer block.
 *
 * @internal
 */
final class AttributeMemo
{
    private string $marks = '';

    private int $limit = -1;

    private int $origin = 0;

    private int $first = -1;

    private int $length = 0;

    private bool $multiple = false;

    private string $replayMark = '';

    public function failure(int $start, int $limit): ?int
    {
        if ($this->limit !== $limit || $start < $this->origin) {
            return null;
        }

        return match ($this->marks[$start - $this->origin] ?? '') {
            'F' => AttributeParser::FAILED,
            'R' => AttributeParser::RAN_OUT,
            default => null,
        };
    }

    /**
     * Include the start itself. After a brace followed by a space the next assignment
     * is already a part of the outer block and a later probe reads it at the same offset.
     */
    public function unquoted(string $value, int $start): void
    {
        if (!str_contains($value, '{')) {
            return;
        }
        if ($this->replayMark !== '') {
            $this->record($start, strlen($value), $this->replayMark);
        } elseif ($this->first < 0) {
            $this->first = $start;
            $this->length = strlen($value);
        } else {
            $this->multiple = true;
        }
    }

    /**
     * A successful block needs no marks. For one span we already know both ends.
     * For several spans, replay the failed scan once to write them directly, keeping
     * temporary storage constant even for millions of short, valid assignments.
     */
    public function needsReplay(int $result, int $limit): bool
    {
        if ($this->first < 0) {
            return false;
        }
        $first = $this->first;
        $multiple = $this->multiple;
        $this->first = -1;
        $this->multiple = false;
        if ($result >= 0) {
            return false;
        }
        if ($limit !== $this->limit || $first < $this->origin) {
            $this->limit = $limit;
            $this->origin = $first;
            $this->marks = '';
        }
        $mark = $result === AttributeParser::RAN_OUT ? 'R' : 'F';
        if ($multiple) {
            $this->replayMark = $mark;

            return true;
        }
        $this->record($first, $this->length, $mark);

        return false;
    }

    public function endReplay(): void
    {
        $this->replayMark = '';
    }

    /**
     * Append only through the last failed value. A probe inside quoted text can fill a gap
     * between two earlier failures, so update that part of the string in place.
     */
    private function record(int $start, int $length, string $mark): void
    {
        $from = $start - $this->origin;
        $end = $from + $length;
        $size = strlen($this->marks);
        if ($from > $size) {
            $this->marks .= str_repeat(' ', $from - $size);
        }
        for ($at = $from; $at < $size && $at < $end; $at++) {
            $this->marks[$at] = $mark;
        }
        if ($end > $at) {
            $this->marks .= str_repeat($mark, $end - $at);
        }
    }
}
