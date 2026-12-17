<?php

declare(strict_types=1);

namespace MarkupCarve\Carve;

use LogicException;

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

    /**
     * Packed offset and length pairs keep dense blocks bounded without copying large values.
     */
    private string $pending = '';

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
        if (str_contains($value, '{')) {
            $this->pending .= pack(PHP_INT_SIZE === 8 ? 'q2' : 'i2', $start, strlen($value));
        }
    }

    public function finish(int $result, int $limit): void
    {
        if ($this->pending === '') {
            return;
        }
        if ($result < 0) {
            $mark = $result === AttributeParser::RAN_OUT ? 'R' : 'F';
            for ($i = 0, $n = strlen($this->pending); $i < $n; $i += 2 * PHP_INT_SIZE) {
                $span = unpack(PHP_INT_SIZE === 8 ? 'qstart/qlength' : 'istart/ilength', $this->pending, $i);
                if ($span === false) {
                    throw new LogicException('Invalid attribute span');
                }
                $this->record($span['start'], $span['length'], $limit, $mark);
            }
        }
        $this->pending = '';
    }

    /**
     * Append only through the last failed value. A probe inside quoted text can fill a gap
     * between two earlier failures, so update that part of the string in place.
     */
    private function record(int $start, int $length, int $limit, string $mark): void
    {
        if ($limit !== $this->limit || $start < $this->origin) {
            $this->limit = $limit;
            $this->origin = $start;
            $this->marks = '';
        }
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
