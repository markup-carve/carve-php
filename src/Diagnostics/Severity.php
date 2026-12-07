<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Diagnostics;

/**
 * The severity of a diagnostic (C2-A-173). `Info` marks import assessments, which report no problem.
 */
enum Severity: string
{
    case Error = 'error';
    case Warning = 'warning';
    case Hint = 'hint';
    case Info = 'info';
}
