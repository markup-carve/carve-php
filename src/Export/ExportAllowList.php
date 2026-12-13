<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Export;

use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Generated\Tables;

/**
 * Whether an export's `allowLosses` takes a code: the render-loss codes of the catalog (C2-H-204) and the export's
 * own codes.
 *
 * @internal
 */
final class ExportAllowList
{
    public function allows(string $code): bool
    {
        return ExportLossCode::tryFrom($code) !== null
            || (Tables::DIAGNOSTICS[$code][1] ?? null) === Channel::RenderLoss->value;
    }
}
