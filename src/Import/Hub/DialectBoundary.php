<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use League\CommonMark\Node\Inline\AbstractInline;

/**
 * A zero-width separator between text runs, removed again before the tree renders.
 *
 * @internal
 */
final class DialectBoundary extends AbstractInline
{
}
