<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

/**
 * A source of the tree that the writer copies. The sources of inline neighbors are one.
 *
 * @internal
 */
final readonly class CopiedSource
{
    /**
     * @param string $source
     * @param bool $isLost Whether the write reports its node. Mostly its fallback is written then.
     */
    public function __construct(public string $source, public bool $isLost = false)
    {
    }

    public function joined(self $next): self
    {
        return new self($this->source . $next->source, $this->isLost);
    }
}
