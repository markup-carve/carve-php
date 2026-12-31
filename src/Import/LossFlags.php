<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

use MarkupCarve\Carve\CarveRenderError;
use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Diagnostic;

/**
 * What the losses of one import refuse, counting those past the loss cap (C2-H-205), for `strictLosses` and the
 * command line.
 *
 * @internal
 */
final readonly class LossFlags
{
    /**
     * @param bool $refusesSource Whether a loss refuses the source-only command line (C2-T-034).
     * @param bool $refusing Whether an unallowed writer loss exists.
     * @param bool $unallowed Whether an unallowed render loss exists.
     * @param bool $excessCells Whether an unallowed loss is a GFM table row with excess cells (C2-T-085).
     */
    public function __construct(
        public bool $refusesSource = false,
        public bool $refusing = false,
        public bool $unallowed = false,
        public bool $excessCells = false,
    ) {
    }

    /**
     * C2-T-085: under `strictLosses` the one shared loss of the GFM importer refuses, as every loss of an HTML import
     * does; its other losses stay entries of the result.
     *
     * @param \MarkupCarve\Carve\Import\ImportResult $result
     * @param bool $strict
     *
     * @throws \MarkupCarve\Carve\CarveRenderError
     *
     * @return \MarkupCarve\Carve\Import\ImportResult
     */
    public function refuseExcessCells(ImportResult $result, bool $strict): ImportResult
    {
        if (!$strict || !$this->excessCells) {
            return $result;
        }

        throw $this->refusal($result);
    }

    public function refusal(ImportResult $result): CarveRenderError
    {
        return new CarveRenderError(array_values(array_filter(
            $result->diagnostics,
            static fn (Diagnostic $d): bool => $d->channel === Channel::RenderLoss,
        )));
    }
}
