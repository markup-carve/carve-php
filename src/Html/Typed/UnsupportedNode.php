<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use RuntimeException;

/**
 * A node or a setting the readonly renderer does not write yet; the caller renders the tree on the engine path.
 *
 * @internal
 */
final class UnsupportedNode extends RuntimeException
{
}
