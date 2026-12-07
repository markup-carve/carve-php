<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated\Option;

/**
 * Source format for PHP import operations.
 *
 */
enum ImportFormat: string
{
    case Html = 'html';
    case Markdown = 'markdown';
    case Gfm = 'gfm';
    case Djot = 'djot';
    case Bbcode = 'bbcode';
}
