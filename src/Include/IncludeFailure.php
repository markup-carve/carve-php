<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Include;

/**
 * Why a host resolver could not give an include's text (C2-N-003, C2-N-065).
 */
enum IncludeFailure: string
{
    case OutsideRoot = 'outside_root';
    case NotFound = 'not_found';
    case Unreadable = 'unreadable';
    case NonText = 'non_text';
    case SizeExceeded = 'size_exceeded';
}
