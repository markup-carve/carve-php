<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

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
     */
    public function __construct(
        public bool $refusesSource = false,
        public bool $refusing = false,
        public bool $unallowed = false,
    ) {
    }
}
