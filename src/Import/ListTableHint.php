<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

use MarkupCarve\Carve\Ast\Node\CellParagraph;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\TableCell;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\DiagnosticCode;

/**
 * C2-M-112: the first flattened cell of each outermost table names the option that keeps its blocks.
 *
 * @internal
 */
final readonly class ListTableHint
{
    /**
     * The same text in carve-js and carve-rs.
     *
     * @var string
     */
    public const MESSAGE = 'The blocks in the cells of this table were flattened; the import option listTable (--list-table) keeps them';

    /**
     * The pointer steps from a table to a cell: group, row and cell, each `children/N`.
     *
     * @var int
     */
    private const CELL_STEPS = 6;

    public function __construct(private Document $document)
    {
    }

    /**
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $losses
     *
     * @return array<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    public function apply(array $losses): array
    {
        $first = [];
        $current = null;
        $cell = '';
        foreach ($losses as $at => $loss) {
            if ($loss->path === null || $loss->knownCode() !== DiagnosticCode::StructureUnspellable) {
                continue;
            }
            // Most losses stand behind the named cell of the table read last.
            if ($current !== null && str_starts_with($loss->path, $current) && strnatcmp($loss->path, $cell) > 0) {
                continue;
            }
            $table = $this->outermostTable($loss->path);
            // The writer reports a cell with a row span before the cells to its left.
            if ($table !== null && (!isset($first[$table]) || strnatcmp($loss->path, (string)$losses[$first[$table]]->path) < 0)) {
                $first[$table] = $at;
                $current = $table . '/';
                $cell = $loss->path;
            }
        }
        foreach ($first as $at) {
            $loss = $losses[$at];
            $losses[$at] = new Diagnostic($loss->code, $loss->severity, $loss->channel, self::MESSAGE, $loss->path, $loss->range);
        }

        return $losses;
    }

    /**
     * The path of the outermost table whose blocks the option keeps, for the path of a cell of blocks; a caption holds no
     * list table.
     */
    private function outermostTable(string $path): ?string
    {
        if (str_contains($path, '/caption/')) {
            return null;
        }
        $steps = explode('/', $path);
        $value = $this->document;
        $table = null;
        foreach (array_slice($steps, 1, preserve_keys: true) as $at => $step) {
            $value = is_array($value) ? ($value[(int)$step] ?? null) : ($value->{$step} ?? null);
            if ($table === null && $value instanceof TableCell && $this->holdsBlocks($value)) {
                $table = implode('/', array_slice($steps, 0, $at + 1 - self::CELL_STEPS));
            }
        }

        return $value instanceof TableCell && $this->holdsBlocks($value) ? $table : null;
    }

    private function holdsBlocks(TableCell $cell): bool
    {
        $only = count($cell->children) === 1 ? $cell->children[0] : null;

        return !$only instanceof CellParagraph && !$only instanceof Paragraph;
    }
}
