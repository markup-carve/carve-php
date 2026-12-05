<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Diagnostics;

/**
 * Internal engine type.
 *
 * @internal
 */
enum Severity: string
{
    case Error = 'error';
    case Warning = 'warning';
    case Hint = 'hint';
}
