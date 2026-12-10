<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Layout;

/**
 * How a table's source spells its rows (C2-L-047).
 */
enum SourceFormat: string
{
    case Pipe = 'pipe';
    case Csv = 'csv';
    case Tsv = 'tsv';
}
