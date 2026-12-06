<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Preservation;

/**
 * C2-T-074: how a target degrades a table field.
 */
enum TableReason: string
{
    case Omitted = 'omitted';
    case Flattened = 'flattened';
    case Conditional = 'conditional';
}
