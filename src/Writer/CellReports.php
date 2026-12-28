<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Diagnostics\Diagnostic;

/**
 * The reports in a table row by the places of its cells.
 *
 * @internal
 */
final class CellReports
{
    /**
     * @var array<int, array<\MarkupCarve\Carve\Diagnostics\Diagnostic>> Those of a cell itself.
     */
    public array $whole = [];

    /**
     * @var array<int, array<\MarkupCarve\Carve\Diagnostics\Diagnostic>> Those of its content.
     */
    public array $inside = [];

    /**
     * @var array<int, array<\MarkupCarve\Carve\Diagnostics\Diagnostic>> Those of its other fields.
     */
    public array $fields = [];

    /**
     * @param int $cell
     * @param string|null $field The field of the cell that the report names or stands in, null for the cell itself.
     * @param \MarkupCarve\Carve\Diagnostics\Diagnostic $report
     */
    public function add(int $cell, ?string $field, Diagnostic $report): void
    {
        match ($field) {
            null => $this->whole[$cell][] = $report,
            'children' => $this->inside[$cell][] = $report,
            default => $this->fields[$cell][] = $report,
        };
    }
}
