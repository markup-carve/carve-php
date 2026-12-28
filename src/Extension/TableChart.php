<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use Closure;
use MarkupCarve\Carve\Extension\View\TableChartTransform;

/**
 * Draws a chart from each pipe table with the attribute `chart=bar`, `chart=line` or `chart=pie`; the table stays below
 * it (C2-X-091).
 */
final class TableChart
{
    /**
     * @var string
     */
    public const NAME = 'carve.tableChart';

    /**
     * @param (\Closure(string): string)|null $build Chart.js JSON in, self-contained HTML out, for static mode; written
     *   unchanged (C2-X-086). Without it static mode writes the table alone.
     * @param \MarkupCarve\Carve\Extension\TableDisplay $table
     * @param string $summary The `<summary>` of the `<details>`.
     *
     * @return \MarkupCarve\Carve\Extension\Bundle
     */
    public static function bundle(
        ?Closure $build = null,
        TableDisplay $table = TableDisplay::Visible,
        string $summary = 'Data table',
    ): Bundle {
        $summary = $table === TableDisplay::Details ? $summary : null;

        // The transform sits on the definition, so a plain render draws the charts.
        return new Bundle([
            new ExtensionDefinition(
                self::NAME,
                '1',
                ['table'],
                renderer: new TableChartRenderer($summary),
                buildTimeRenderer: $build === null ? null : new TableChartRenderer($summary, $build),
                documentTransform: new TableChartTransform(),
                trustedRaw: true,
            ),
        ]);
    }
}
