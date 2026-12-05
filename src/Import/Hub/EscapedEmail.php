<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use League\CommonMark\Node\Inline\AbstractInline;

/**
 * The escaped plus of a GFM email literal, until the parsed tree shows whether the literal's text stayed whole.
 *
 * @internal
 */
final class EscapedEmail extends AbstractInline
{
    public function __construct(public readonly string $before, public readonly string $after)
    {
        parent::__construct();
    }
}
