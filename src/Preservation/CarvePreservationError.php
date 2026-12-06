<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Preservation;

use MarkupCarve\Carve\CarveException;
use RuntimeException;

/**
 * C2-T-074: `strictPreservation` refused a report with findings; the report rides on the error.
 */
final class CarvePreservationError extends RuntimeException implements CarveException
{
    public function __construct(public readonly TablePreservationReport $report)
    {
        parent::__construct(sprintf('table structure loses %d field(s) in %s', $report->totalDiagnostics, $report->target->value));
    }
}
