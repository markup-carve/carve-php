<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use MarkupCarve\Carve\Diagnostics\Confidence;
use MarkupCarve\Carve\Diagnostics\Fidelity;
use MarkupCarve\Carve\Diagnostics\Severity;

/**
 * The fields of a GFM import assessment that depend only on the construct type and how the import kept it.
 *
 * @internal
 */
final readonly class AssessmentTemplate
{
    public function __construct(
        public string $code,
        public Severity $severity,
        public string $message,
        public Fidelity $fidelity,
        public Confidence $confidence,
    ) {
    }
}
