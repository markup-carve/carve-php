<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Include;

use RuntimeException;

/**
 * An include the typed parse does not expand yet (sections, delimited tables, code with a caption, snippet
 * definitions or colliding outside definitions in an included file); the caller parses with the engine instead.
 *
 * @internal
 */
final class TypedIncludeFallback extends RuntimeException
{
}
