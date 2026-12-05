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
        return (new ParseSession($this->sink))->parse($source, $fileStart);
    }
}
