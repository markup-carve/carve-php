<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Block;

/**
 * Entry point retained for existing parser callers.
 *
 * @internal
 */
final class BlockParser
{
    public function __construct(private Sink $sink)
    {
    }

    public function parse(string $source, bool $fileStart = true): Frame
    {
        // The parse builds an acyclic tree; cycle collection while it grows costs time quadratic in the node count.
        $collecting = gc_enabled();
        if ($collecting) {
            gc_disable();
        }
        try {
            return (new ParseSession($this->sink))->parse($source, $fileStart);
        } finally {
            if ($collecting) {
                gc_enable();
            }
        }
    }
}
