<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Ast;

/**
 * What a syntax token of an editor snapshot marks, as carve-js names it.
 */
enum EditorTokenRole: string
{
    case BlockMarker = 'block-marker';
    case OpenMarker = 'open-marker';
    case CloseMarker = 'close-marker';
    case Destination = 'destination';
    case Attribute = 'attribute';
    case FenceOpen = 'fence-open';
    case FenceClose = 'fence-close';
    case TableMarker = 'table-marker';
}
