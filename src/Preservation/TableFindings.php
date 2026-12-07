<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Preservation;

/**
 * The bounded findings of one assessment: every finding counts, at most `$max` are kept, and the kept ones of a table
 * follow the matrix field order.
 *
 * @internal
 */
final class TableFindings
{
    /**
     * @var array<\MarkupCarve\Carve\Preservation\TableFinding>
     */
    private array $kept = [];

    /**
     * The findings of the current table, by field value.
     *
     * @var array<string, array<\MarkupCarve\Carve\Preservation\TableFinding>>
     */
    private array $pending = [];

    private int $count = 0;

    public function __construct(private readonly int $max)
    {
    }

    public function add(string $path, TableField $field, TableReason $reason): void
    {
        $this->count++;
        $entries = $this->pending[$field->value] ?? [];
        if (count($entries) < $this->max) {
            $entries[] = new TableFinding($path, $field, $reason);
        }
        $this->pending[$field->value] = $entries;
    }

    public function finishTable(): void
    {
        foreach (TableField::cases() as $field) {
            foreach ($this->pending[$field->value] ?? [] as $finding) {
                if (count($this->kept) < $this->max) {
                    $this->kept[] = $finding;
                }
            }
        }
        $this->pending = [];
    }

    public function report(TableTarget $target): TablePreservationReport
    {
        return new TablePreservationReport($target, $this->kept, $this->count, $this->max);
    }
}
