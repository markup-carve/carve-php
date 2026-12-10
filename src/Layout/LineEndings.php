<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Layout;

/**
 * The line endings of the source a layout record keeps (C2-L-009).
 */
enum LineEndings: string
{
    case None = 'none';
    case Lf = 'lf';
    case Crlf = 'crlf';
    case Cr = 'cr';
    case Varied = 'mixed';
}
