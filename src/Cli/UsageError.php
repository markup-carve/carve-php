<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Cli;

use RuntimeException;

/**
 * A command line the command does not accept; the command line reports it as `usage` (`data/cli.json`).
 *
 * @internal
 */
final class UsageError extends RuntimeException
{
}
