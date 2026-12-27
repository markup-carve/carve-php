<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Inline;

use MarkupCarve\Carve\AttributeKeyIndex;
use MarkupCarve\Carve\Attrs;

/**
 * The attribute blocks glued to one host after another. One key index serves all blocks of a host, and the variants of
 * a key merge once behind the last one: per block, each of the two would go over all earlier keys again.
 *
 * @internal
 */
final class AttributeRun
{
    private ?InlineBuilder $host = null;

    private ?AttributeKeyIndex $keys = null;

    public function add(Attrs $attrs, InlineBuilder $host): void
    {
        if ($host !== $this->host) {
            $this->finish();
            $this->host = $host;
            $this->keys = new AttributeKeyIndex();
        }
        $attrs->applyToBuilder($host, $this->keys);
    }

    public function finish(): void
    {
        if ($this->host !== null) {
            $this->host->attrs?->endRun($this->host);
        }
    }
}
