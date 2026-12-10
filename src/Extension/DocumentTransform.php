<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use Closure;

/**
 * A named host pass over a copy of the resolved render view (C2-X-053).
 */
final class DocumentTransform
{
    public readonly ViewTransform $transform;

    /**
     * @param string $name
     * @param \MarkupCarve\Carve\Extension\ViewTransform|\Closure $transform A closure has the shape of
     *   `ViewTransform::transform()`.
     */
    public function __construct(public readonly string $name, ViewTransform|Closure $transform)
    {
        $this->transform = $transform instanceof Closure ? new ClosureViewTransform($transform) : $transform;
    }
}
