<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use League\CommonMark\Node\Block\AbstractBlock;

/**
 * Internal engine type.
 *
 * @internal
 */
final class MarkdownDialectFence extends AbstractBlock
{
    public function __construct(public readonly string $line)
    {
        parent::__construct();
    }
}
