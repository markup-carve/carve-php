<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Merge;

/**
 * The reason codes of `CarveMergeError` in `data/errors.json` (C2-T-080); a later contract version may add a code.
 */
enum MergeErrorReason: string
{
    case InconsistentState = 'inconsistent-state';
}
