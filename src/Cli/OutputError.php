<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Cli;

use RuntimeException;

/**
 * A file the command cannot write; the command line reports it as `output-unwritable` (`data/cli.json`).
 *
 * @internal
 */
final class OutputError extends RuntimeException
{
}
