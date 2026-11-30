<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Export;

/**
 * The Markdown written so far for a run of blocks, and the marker of the list it ends with.
 *
 * @internal
 */
final class BlockRun
{
    public string $out = '';

    public ?string $previous = null;
}
