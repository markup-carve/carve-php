<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Preservation;

/**
 * C2-T-074: the table fields the matrix checks, in report order.
 */
enum TableField: string
{
    case CaptionAssociation = 'caption-association';
    case CaptionShort = 'caption-short';
    case GroupPartition = 'group-partition';
    case RowOrder = 'row-order';
    case HeaderRole = 'header-role';
    case CellSpan = 'cell-span';
    case Attributes = 'attributes';
    case ColumnWidth = 'column-width';
    case CellAlignment = 'cell-alignment';
    case CellBlocks = 'cell-blocks';
    case HeaderAssociation = 'header-association';
}
