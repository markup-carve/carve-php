<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Export;

use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Generated\Tables;

/**
 * The `allowLosses` of an export: the render-loss codes of the catalog (C2-H-204) and the export's own codes.
 *
 * @internal
 */
final class ExportAllowList
{
    /**
     * @param mixed $codes
     *
     * @throws \MarkupCarve\Carve\CarveOptionError
     *
     * @return array<string, true>
     */
    public function of(mixed $codes): array
    {
        if (!is_array($codes) || !array_is_list($codes)) {
            throw new CarveOptionError('allowLosses', 'not a list');
        }
        $allowed = [];
        foreach ($codes as $code) {
            if (!is_string($code) || !$this->allows($code)) {
                throw new CarveOptionError('allowLosses', json_encode($code) . ' is no loss code of an export');
            }
            $allowed[$code] = true;
        }

        return $allowed;
    }

    public function allows(string $code): bool
    {
        return ExportLossCode::tryFrom($code) !== null
            || (Tables::DIAGNOSTICS[$code][1] ?? null) === Channel::RenderLoss->value;
    }
}
