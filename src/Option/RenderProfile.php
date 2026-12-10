<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Option;

/**
 * Rendering profile selected by the typed options API.
 */
enum RenderProfile: string
{
    case Full = 'full';
    case Article = 'article';
    case Comment = 'comment';
    case Minimal = 'minimal';
}
