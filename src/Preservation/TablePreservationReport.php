<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Preservation;

use JsonSerializable;

/**
 * C2-T-074: the table preservation report of one target. It is never complete: the matrix covers table structure only.
 */
final class TablePreservationReport implements JsonSerializable
{
    /**
     * @var string
     */
    public const ASSESSMENT = 'table-structure-v2';

    /**
     * @var array<string>
     */
    public const UNCHECKED = ['non-table-semantics', 'assets', 'renderer-extensions', 'host-processing'];

    public readonly bool $complete;

    public readonly bool $truncated;

    /**
     * @param \MarkupCarve\Carve\Preservation\TableTarget $target
     * @param array<\MarkupCarve\Carve\Preservation\TableFinding> $diagnostics At most `$maxDiagnostics`, in matrix order per table.
     * @param int $totalDiagnostics Every finding, retained or not.
     * @param int $maxDiagnostics
     */
    public function __construct(
        public readonly TableTarget $target,
        public readonly array $diagnostics,
        public readonly int $totalDiagnostics,
        public readonly int $maxDiagnostics,
    ) {
        $this->complete = false;
        $this->truncated = $totalDiagnostics > count($diagnostics);
    }

    /**
     * @return array<\MarkupCarve\Carve\Preservation\TableField>
     */
    public function checked(): array
    {
        return TableField::cases();
    }

    /**
     * The report as JSON-ready data, in the field order of carve-js.
     *
     * @return array{assessment: string, target: string, complete: bool, checked: array<string>, unchecked: array<string>,
     *   diagnostics: array<array{code: string, path: string, field: string, reason: string}>, totalDiagnostics: int,
     *   truncated: bool, maxDiagnostics: int}
     */
    public function jsonSerialize(): array
    {
        $diagnostics = [];
        foreach ($this->diagnostics as $finding) {
            $diagnostics[] = $finding->jsonSerialize();
        }

        return [
            'assessment' => self::ASSESSMENT,
            'target' => $this->target->value,
            'complete' => $this->complete,
            'checked' => array_map(static fn (TableField $field): string => $field->value, TableField::cases()),
            'unchecked' => self::UNCHECKED,
            'diagnostics' => $diagnostics,
            'totalDiagnostics' => $this->totalDiagnostics,
            'truncated' => $this->truncated,
            'maxDiagnostics' => $this->maxDiagnostics,
        ];
    }
}
