<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Merge;

/**
 * C2-T-064: why a three-way merge could not combine two changes.
 */
enum ConflictReason: string
{
    case BothChanged = 'both-changed';
    case DeleteEdit = 'delete-edit';
    case ConcurrentSequenceEdit = 'concurrent-sequence-edit';
    case IdentityCollision = 'identity-collision';
    case ResultInvalid = 'result-invalid';
}
