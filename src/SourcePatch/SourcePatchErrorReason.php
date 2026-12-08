<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\SourcePatch;

/**
 * The reason codes of `CarveSourcePatchError` in `data/errors.json` (C2-T-080); a later contract version may add a code.
 */
enum SourcePatchErrorReason: string
{
    case AmbiguousInsertion = 'ambiguous-insertion';
    case InvalidFingerprint = 'invalid-fingerprint';
    case InvalidPatch = 'invalid-patch';
    case InvalidUtf8Boundary = 'invalid-utf8-boundary';
    case OutOfBounds = 'out-of-bounds';
    case OutOfOrderOrOverlap = 'out-of-order-or-overlap';
    case StaleSource = 'stale-source';
    case UnsupportedVersion = 'unsupported-version';
}
