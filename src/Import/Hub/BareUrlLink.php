<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use League\CommonMark\Extension\CommonMark\Node\Inline\Link;

/**
 * Bare GFM URLs keep their 0.1 href encoding when authored link destinations regain their literal spelling.
 *
 * @internal
 */
final class BareUrlLink extends Link
{
}
