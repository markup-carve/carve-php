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
    /**
     * Pairs of start and end offsets of bare values that contain a brace.
     *
     * @var list<int>
     */
    private array $pending = [];

    private string $failed = '';

    private int $limit = -1;

    private int $origin = 0;

    public function failure(int $start, int $limit): ?int
    {
        if ($this->limit !== $limit || $start < $this->origin) {
            return null;
        }

        return match ($this->failed[$start - $this->origin] ?? '') {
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
            $this->pending[] = $start;
            $this->pending[] = $start + strlen($value);
        }
    }

    public function finish(int $result, int $limit): void
    {
        if ($this->pending === []) {
            return;
        }
        if ($result < 0) {
            $this->recordFailure($result, $limit);
        }
        $this->pending = [];
    }

    /**
     * One byte per position, even for a value full of braces and equals signs.
     */
    private function recordFailure(int $result, int $limit): void
    {
        if ($limit !== $this->limit || $this->pending[0] < $this->origin) {
            $this->limit = $limit;
            $this->origin = $this->pending[0];
            $this->failed = str_repeat(' ', $limit - $this->origin);
        }
        $mark = $result === AttributeParser::RAN_OUT ? 'R' : 'F';
        for ($i = 0, $count = count($this->pending); $i < $count; $i += 2) {
            $end = $this->pending[$i + 1] - $this->origin;
            for ($at = $this->pending[$i] - $this->origin; $at < $end; $at++) {
                $this->failed[$at] = $mark;
            }
        }
    }
}
