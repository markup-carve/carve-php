<?php

declare(strict_types=1);

namespace MarkupCarve\Carve;

use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Diagnostic;

/**
 * `strictLosses`: a render with a loss or a failed transform is refused.
 *
 * @internal
 */
final readonly class StrictLosses
{
    public function __construct(private EngineOptions $opts)
    {
    }

    /**
     * @throws \MarkupCarve\Carve\CarveRenderError
     */
    public function html(RenderResult $result): string
    {
        $lost = array_values(array_filter(
            $result->diagnostics,
            static fn (Diagnostic $d): bool => $d->channel === Channel::RenderLoss,
        ));
        if ($lost !== [] && $this->opts->strictLosses) {
            throw new CarveRenderError($lost);
        }

        return $result->html;
    }
}
