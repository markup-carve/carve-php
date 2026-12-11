<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Include;

/**
 * Why a host resolver could not give an include's text (C2-N-003, C2-N-065).
 */
enum IncludeFailure: string
{
    case OutsideRoot = 'outside-root';
    case NotFound = 'not-found';
    case Unreadable = 'unreadable';
    case NonText = 'non-text';
    case SizeExceeded = 'size-exceeded';
}
