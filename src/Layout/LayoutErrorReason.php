<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Layout;

/**
 * The reason codes of `CarveLayoutError` in `data/errors.json` (C2-T-080); a later contract version may add a code.
 */
enum LayoutErrorReason: string
{
    case EntryOrder = 'entry-order';
    case InvalidEncoding = 'invalid-encoding';
    case InvalidRange = 'invalid-range';
    case InvalidRecord = 'invalid-record';
    case InvalidWraps = 'invalid-wraps';
    case TreeMismatch = 'tree-mismatch';
    case UnpairedRaw = 'unpaired-raw';
    case UnsupportedVersion = 'unsupported-version';
}
