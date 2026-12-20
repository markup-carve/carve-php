<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Option;

use MarkupCarve\Carve\Generated\Tables;

/**
 * State of a configured lint rule.
 */
enum RuleState: string
{
    case On = 'on';
    case Off = 'off';

    public static function accepts(string $code): bool
    {
        return isset(Tables::LINT_CATALOG[$code]) || (Tables::DIAGNOSTICS[$code][1] ?? null) === 'parse';
    }
}
