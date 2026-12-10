<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

/**
 * How `FencedRender` writes a fence body: escaped source text, or a JSON script element.
 */
enum FenceContent: string
{
    case Text = 'text';
    case Json = 'json';
}
