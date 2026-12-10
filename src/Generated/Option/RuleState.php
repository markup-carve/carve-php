<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated\Option;

/**
 * State of a configured lint rule.
 *
 */
enum RuleState: string
{
    case On = 'on';
    case Off = 'off';
}
