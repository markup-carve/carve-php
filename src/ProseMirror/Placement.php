<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\ProseMirror;

/**
 * Where a declared ProseMirror node is saved in the Carve tree.
 */
enum Placement: string
{
    case Inline = 'span';
    case Block = 'div';
}
