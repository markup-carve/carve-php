<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension\Output;

use RuntimeException;

/**
 * C2-X-084: renderer output that fails the check; the host writes the fallback (C2-X-050).
 *
 * @internal
 */
final class InvalidOutput extends RuntimeException
{
}
