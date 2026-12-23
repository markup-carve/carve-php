<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension\View;

use MarkupCarve\Carve\Extension\ViewTransform;

/**
 * A built-in transform that puts core content in the fallback of a node (C2-X-022), whose HTML depends on render options.
 *
 * @internal
 */
interface BuildsFallbacks extends ViewTransform
{
    public function withFallback(CoreFallback $fallback): ViewTransform;
}
