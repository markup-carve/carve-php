<?php

declare(strict_types=1);

namespace MarkupCarve\Carve;

/**
 * C2-T-054: the resolved render view of a document as JSON (render-view-schema.json). Its transient fields, such as
 * a snippet copy's `origin`, are no interchange fields, so the view is not a `Document`.
 */
final readonly class RenderView
{
    public function __construct(public string $json)
    {
    }
}
