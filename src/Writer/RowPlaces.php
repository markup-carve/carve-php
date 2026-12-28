<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\Node\TableBody;
use MarkupCarve\Carve\Ast\Node\TableFoot;
use MarkupCarve\Carve\Ast\Node\TableHead;
use MarkupCarve\Carve\Generated\WriterBlocks as BlockSpelling;

/**
 * The source lines of the rows of a pipe table. A row with continuation lines carries no position (C2-A-158), so its lines
 * are found behind the row above it.
 *
 * @internal
 */
final readonly class RowPlaces
{
    public function __construct(private string $source)
    {
    }

    /**
     * @return array<int, array{int, int}> The start and the end of each row by its index, without the rows of a
     *   delimited table.
     */
    public function of(FormTable $read): array
    {
        $start = $this->start($read->table);
        if ($start === null) {
            return [];
        }
        $column = $start - $this->lineStart($start);
        $places = [];
        $next = $start;
        foreach ($read->rows as $index => $row) {
            $from = $row->row->pos->startOffset ?? $next;
            while ($from !== null && ($this->source[$from] ?? '') !== BlockSpelling::PIPE) {
                $from = $this->below($from, $column);
            }
            if ($from === null) {
                break;
            }
            $last = $from;
            $next = $this->below($from, $column);
            while ($next !== null && $this->source[$next] === '+') {
                $last = $next;
                $next = $this->below($next, $column);
            }
            $places[$index] = [$from, $this->lineEnd($last)];
            if ($next === null) {
                break;
            }
        }

        return $places;
    }

    /**
     * @param array{int, int} $place
     *
     * @return non-empty-array<string> The lines of a row without what stands in front of them.
     */
    public function lines(array $place): array
    {
        [$from, $end] = $place;
        $column = $from - $this->lineStart($from);
        $lines = explode("\n", substr($this->source, $from, $end - $from));

        return [$lines[0], ...array_map(static fn (string $line): string => substr($line, $column), array_slice($lines, 1))];
    }

    /**
     * What stands in front of a further line of the row at `$offset`: the quote marks, and blanks for all else.
     */
    public function prefix(int $offset): string
    {
        $start = $this->lineStart($offset);

        return (string)preg_replace('/(?<! |^)>|>(?! )|[^> ]/', ' ', substr($this->source, $start, $offset - $start));
    }

    private function start(Table $table): ?int
    {
        $group = $table->children[0] ?? null;

        return $group instanceof TableHead || $group instanceof TableBody || $group instanceof TableFoot
            ? $group->pos?->startOffset : null;
    }

    private function lineStart(int $offset): int
    {
        $break = $offset === 0 ? false : strrpos($this->source, "\n", $offset - strlen($this->source) - 1);

        return $break === false ? 0 : $break + 1;
    }

    private function lineEnd(int $offset): int
    {
        $break = strpos($this->source, "\n", $offset);

        return $break === false ? strlen($this->source) : $break;
    }

    /**
     * The offset at `$column` in the line below `$offset`, or null where that line ends in front of it.
     */
    private function below(int $offset, int $column): ?int
    {
        $below = $this->lineEnd($offset) + 1 + $column;

        return $below < strlen($this->source) && $below <= $this->lineEnd($below - $column) ? $below : null;
    }
}
