<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Merge;

use MarkupCarve\Carve\CarveException;
use UnexpectedValueException;

/**
 * A merge that cannot produce a result at all (C2-T-063); a structural conflict is a `Conflicted` result instead.
 */
final class CarveMergeError extends UnexpectedValueException implements CarveException
{
    public function __construct(string $detail, public readonly MergeErrorReason $reason = MergeErrorReason::InconsistentState)
    {
        parent::__construct($detail);
    }
}
