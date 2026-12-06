<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\ReversiblePatch;

/**
 * The kind of a semantic tree change (C2-T-073).
 */
enum TreeChangeKind: string
{
    case Added = 'added';
    case Removed = 'removed';
    case Moved = 'moved';
    case Changed = 'changed';
}
