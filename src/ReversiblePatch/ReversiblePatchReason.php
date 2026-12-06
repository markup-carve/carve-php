<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\ReversiblePatch;

/**
 * Why a reversible tree patch was refused (C2-T-072).
 */
enum ReversiblePatchReason: string
{
    case UnsupportedVersion = 'unsupported-version';
    case InvalidPatch = 'invalid-patch';
    case StaleInput = 'stale-input';
    case ReplayRefused = 'replay-refused';
    case ResultFingerprintMismatch = 'result-fingerprint-mismatch';
}
