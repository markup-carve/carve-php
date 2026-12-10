<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

/**
 * The reason codes of `ImportInputError` in `data/errors.json` (C2-T-080); a later contract version may add a code.
 */
enum ImportInputReason: string
{
    case InputTooLong = 'input-too-long';
    case InvalidEncoding = 'invalid-encoding';
    case InvalidInput = 'invalid-input';
    case TooDeep = 'too-deep';
}
