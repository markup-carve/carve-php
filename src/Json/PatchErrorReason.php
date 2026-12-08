<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Json;

/**
 * The reason codes of `CarvePatchError` in `data/errors.json` (C2-T-080); a later contract version may add a code.
 */
enum PatchErrorReason: string
{
    case InvalidOperation = 'invalid-operation';
    case InvalidPatch = 'invalid-patch';
    case MissingMember = 'missing-member';
    case ResultInvalid = 'result-invalid';
    case StaleTree = 'stale-tree';
    case TestFailed = 'test-failed';
}
