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
    /**
     * Plus forms the last parse recognized (C2-B-240 to C2-B-253).
     *
     * @var array<int, \MarkupCarve\Carve\Block\PlusEvent>
     */
    public array $plusEvents = [];

    public ?ContentLines $contentLines = null;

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
            $session = new ParseSession($this->sink);
            $doc = $session->parse($source, $fileStart);
            $this->plusEvents = $session->plusEvents;
            $this->contentLines = $session->contentLines;

            return $doc;
        } finally {
            if ($collecting) {
                gc_enable();
            }
        }
    }
}
