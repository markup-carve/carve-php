<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed\Diff;

/**
 * Reads the groups, rows and cells of one table. Table tags inside a cell belong to its content, except the end tag of
 * the cell.
 *
 * @internal
 */
final class DiffTableReader
{
    /**
     * @var list<\MarkupCarve\Carve\Html\Typed\Diff\DiffTableGroup>
     */
    private array $groups = [];

    private int $end = -1;

    private int $depth = 1;

    /**
     * @var array{string, string, int}|null The name, opening tag and start of the open group.
     */
    private ?array $group = null;

    /**
     * @var list<\MarkupCarve\Carve\Html\Typed\Diff\DiffTableRow>
     */
    private array $rows = [];

    /**
     * @var array{int, string}|null The start and opening tag of the open row.
     */
    private ?array $row = null;

    /**
     * @var list<string>
     */
    private array $cells = [];

    private int $cellsEnd = 0;

    private bool $exact = true;

    /**
     * @var array{int, string}|null The start and name of the open cell.
     */
    private ?array $cell = null;

    public function __construct(private readonly string $html)
    {
    }

    /**
     * @return array{list<\MarkupCarve\Carve\Html\Typed\Diff\DiffTableGroup>, int}|null The groups and the start of the
     *   closing tag of the table.
     */
    public function read(): ?array
    {
        if (!str_starts_with($this->html, '<table')) {
            return null;
        }
        $from = DiffTable::caption($this->html)[1] ?? (int)strpos($this->html, '>') + 1;
        $tag = '~<(/?)(table|thead|tbody|tfoot|tr|td|th)(?=[\s/>])[^>]*>~i';
        preg_match_all($tag, $this->html, $tags, PREG_OFFSET_CAPTURE | PREG_SET_ORDER, $from);
        foreach ($tags as [[$source, $start], [$slash], [$name]]) {
            if (!$this->tag(strtolower($name), $slash !== '', $start, $start + strlen($source))) {
                return null;
            }
        }

        return $this->end < 0 ? null : [$this->groups, $this->end];
    }

    /**
     * False for a tag that no table of ours has at its place.
     */
    private function tag(string $name, bool $closes, int $from, int $to): bool
    {
        if ($name === 'table') {
            return $this->table($closes, $from);
        }
        if ($this->depth !== 1) {
            return $this->depth > 1;
        }
        if ($name === 'td' || $name === 'th') {
            return $this->cellTag($name, $closes, $from, $to);
        }
        if ($this->cell !== null) {
            return true;
        }

        return $name === 'tr' ? $this->rowTag($closes, $from, $to) : $this->groupTag($name, $closes, $from, $to);
    }

    private function table(bool $closes, int $from): bool
    {
        $this->depth += $closes ? -1 : 1;
        if ($this->depth === 0) {
            $this->end = $from;
        }

        return $this->depth > 0 ? $this->cell !== null : $this->depth === 0 && $this->group === null;
    }

    private function groupTag(string $name, bool $closes, int $from, int $to): bool
    {
        if ($this->row !== null || ($this->group !== null) !== $closes) {
            return false;
        }
        if ($this->group === null) {
            $this->group = [$name, substr($this->html, $from, $to - $from), $from];

            return true;
        }
        $this->groups[] = new DiffTableGroup($this->group[0], $this->group[1], $this->group[2], $this->rows);
        $this->group = null;
        $this->rows = [];

        return true;
    }

    private function rowTag(bool $closes, int $from, int $to): bool
    {
        if (!$closes) {
            if ($this->row !== null || $this->group === null) {
                return false;
            }
            $this->row = [$from, substr($this->html, $from, $to - $from)];
            $this->cells = [];
            $this->cellsEnd = $to;
            $this->exact = true;

            return true;
        }
        if ($this->row === null) {
            return false;
        }
        [$start, $open] = $this->row;
        $exact = $this->exact && $this->cellsEnd === $from;
        $this->rows[] = new DiffTableRow(substr($this->html, $start, $to - $start), $open, $exact ? $this->cells : null);
        $this->row = null;

        return true;
    }

    private function cellTag(string $name, bool $closes, int $from, int $to): bool
    {
        if ($this->row === null) {
            return false;
        }
        if ($this->cell === null) {
            $this->exact = $this->exact && !$closes && $this->cellsEnd === $from;
            $this->cell = $closes ? null : [$from, $name];
        } elseif ($closes && $this->cell[1] === $name) {
            $this->cells[] = substr($this->html, $this->cell[0], $to - $this->cell[0]);
            $this->cellsEnd = $to;
            $this->cell = null;
        }

        return true;
    }
}
