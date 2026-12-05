<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated\Option;

/**
 * Internal engine type.
 *
 * @internal
 */
enum RenderProfile: string
{
    case Full = 'full';
    case Article = 'article';
    case Comment = 'comment';
    case Minimal = 'minimal';
}
