<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Support;

use MarkupCarve\Carve\Import\ImportResult;

/**
 * The codes of an import's entries other than its construct assessments (carve#7059).
 */
final class ImportLosses
{
    /**
     * @return array<string>
     */
    public static function codes(ImportResult $result): array
    {
        $codes = [];
        foreach ($result->diagnostics as $diagnostic) {
            if ($diagnostic->channel->value !== 'import-assessment') {
                $codes[] = $diagnostic->code->value;
            }
        }

        return $codes;
    }
}
