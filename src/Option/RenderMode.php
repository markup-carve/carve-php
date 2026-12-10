<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Option;

/**
 * Rendering mode selected by the typed options API.
 */
enum RenderMode: string
{
    case Interactive = 'interactive';
    case Static = 'static';
}
