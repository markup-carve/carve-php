<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated\Option;

/**
 * Internal engine type.
 *
 * @internal
 */
enum ImportFormat: string
{
    case Html = 'html';
    case Markdown = 'markdown';
    case Gfm = 'gfm';
    case Djot = 'djot';
}
