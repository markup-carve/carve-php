<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated\Option;

/**
 * Internal engine type.
 *
 * @internal
 */
enum HeadingIds: string
{
    case Off = 'off';
    case KeepCase = 'keep-case';
    case Lower = 'lower';
    case Ascii = 'ascii';
    case AsciiLower = 'ascii-lower';
    case AsciiStrict = 'ascii-strict';
    case AsciiStrictLower = 'ascii-strict-lower';
}
