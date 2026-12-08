<?php

declare(strict_types=1);

namespace MarkupCarve\Carve;

/**
 * The reason codes of `CarveOptionError` in `data/errors.json` (C2-T-080); a later contract version may add a code.
 */
enum OptionErrorReason: string
{
    case InvalidValue = 'invalid-value';
    case UnknownOption = 'unknown-option';
    case UnreadOption = 'unread-option';
    case UnsupportedOption = 'unsupported-option';
}
