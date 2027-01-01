<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Inline;

/**
 * Where a part of a content starts: how the scans that settle the notes stand there, and the one with every caret pair open
 * where that reads the text in front in another way.
 *
 * @internal
 */
final readonly class PartMark
{
    public function __construct(public ScanMark $scan = new ScanMark(), public ?FirstMark $first = null)
    {
    }
}
