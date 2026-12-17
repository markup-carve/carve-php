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
     * One byte per position, including pending values. Only completed failures can reject a probe.
     */
    private string $marks = '';

    private int $limit = -1;

    private int $origin = 0;

    private ?int $first = null;

    private int $end = 0;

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
    public function unquoted(string $value, int $start, int $limit): void
    {
        if (!str_contains($value, '{')) {
            return;
        }
        if ($limit !== $this->limit || $start < $this->origin) {
            $this->limit = $limit;
            $this->origin = $start;
            $this->marks = str_repeat(' ', $limit - $start);
        }
        $from = $start - $this->origin;
        $this->first ??= $from;
        $this->end = $from + strlen($value);
        for ($at = $from; $at < $this->end; $at++) {
            $this->marks[$at] = '?';
        }
    }

    public function finish(int $result): void
    {
        if ($this->first === null) {
            return;
        }
        $mark = match ($result) {
            AttributeParser::FAILED => 'F',
            AttributeParser::RAN_OUT => 'R',
            default => ' ',
        };
        for ($at = $this->first; $at < $this->end; $at++) {
            if ($this->marks[$at] === '?') {
                $this->marks[$at] = $mark;
            }
        }
        $this->first = null;
    }
}
