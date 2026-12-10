<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Layout;

/**
 * The encoding of the `source` of a layout record (C2-L-007).
 */
enum LayoutEncoding: string
{
    case Utf8 = 'utf-8';
    case Base64 = 'base64';
}
