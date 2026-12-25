<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension\View;

use MarkupCarve\Carve\EngineOptions;
use MarkupCarve\Carve\Extension\ViewTransform;

/**
 * A built-in transform that measures what the render writes, which depends on the render options.
 *
 * @internal
 */
interface ReadsOptions extends ViewTransform
{
    public function withOptions(EngineOptions $options): ViewTransform;
}
