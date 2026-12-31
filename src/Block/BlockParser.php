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

    public function __construct(private Sink $sink)
    {
    }

    /**
     * @param string $source
     * @param bool $fileStart
     * @param int $depth The containers around the source that count toward the depth cap (C2-B-190).
     * @param bool $skipMark Whether a byte-order mark at the start is skipped; an included text comes without its own.
     */
    public function parse(string $source, bool $fileStart = true, int $depth = 0, bool $skipMark = true): Frame
    {
        // The parse builds an acyclic tree; cycle collection while it grows costs time quadratic in the node count.
        $collecting = gc_enabled();
        if ($collecting) {
            gc_disable();
        }
        try {
            $session = new ParseSession($this->sink);
            $doc = $session->parse($source, $fileStart, $depth, $skipMark);
            $this->plusEvents = $session->plusEvents;

            return $doc;
        } finally {
            if ($collecting) {
                gc_enable();
            }
        }
    }
}
