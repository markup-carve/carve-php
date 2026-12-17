<?php

declare(strict_types=1);

namespace MarkupCarve\Carve;

use Closure;

/**
 * Failure spans for one scan of one source. A nested bare assignment inside an unquoted value
 * reaches the same delimiter (C2-I-032), then reads the same remaining parts as the outer block.
 *
 * @internal
 */
final class AttributeMemo
{
    /**
     * @var int
     */
    private const PAGE = 1024;

    /**
     * Allocate only pages containing a failure. Two probes can be far apart in the same source.
     *
     * @var array<int, string>
     */
    private array $pages = [];

    private int $limit = -1;

    private int $first = -1;

    private int $firstEnd = 0;

    private int $lastEnd = 0;

    private string $replayMark = '';

    public function failure(int $start, int $limit): ?int
    {
        if ($this->limit !== $limit) {
            return null;
        }

        return match ($this->pages[intdiv($start, self::PAGE)][$start % self::PAGE] ?? '') {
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
        $end = $start + strlen($value);
        if ($this->replayMark !== '') {
            $this->record($start, $end, $this->replayMark);

            return;
        }
        if ($this->first < 0) {
            $this->first = $start;
            $this->firstEnd = $end;
        }
        $this->lastEnd = $end;
    }

    /**
     * A successful block needs no marks. For one span we already know both ends.
     * Save only the bounds while reading, even for millions of short, valid assignments.
     */
    public function needsReplay(int $result, int $limit): bool
    {
        if ($this->first < 0) {
            return false;
        }
        $first = $this->first;
        $this->first = -1;
        if ($result >= 0) {
            return false;
        }
        if ($limit !== $this->limit) {
            $this->limit = $limit;
            $this->pages = [];
        }
        $mark = $result === AttributeParser::RAN_OUT ? 'R' : 'F';
        $this->record($first, $this->firstEnd, $mark);
        if ($this->firstEnd === $this->lastEnd) {
            return false;
        }
        $this->replayMark = $mark;

        return true;
    }

    /**
     * Only the already validated parts between the first and last relevant values need a second visit.
     *
     * @param string $source
     * @param \Closure(int): int $part
     */
    public function replay(string $source, Closure $part): void
    {
        $at = $this->firstEnd;
        while ($at < $this->lastEnd) {
            $at += strspn($source, ' ', $at);
            $next = $part($at);
            if ($next <= $at) {
                break;
            }
            $at = $next;
        }
        $this->replayMark = '';
    }

    private function record(int $start, int $end, string $mark): void
    {
        while ($start < $end) {
            $page = intdiv($start, self::PAGE);
            $offset = $start % self::PAGE;
            $length = min(self::PAGE - $offset, $end - $start);
            $this->pages[$page] = substr_replace(
                $this->pages[$page] ?? str_repeat(' ', self::PAGE),
                str_repeat($mark, $length),
                $offset,
                $length,
            );
            $start += $length;
        }
    }
}
