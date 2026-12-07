<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Layout;

/**
 * Whether a block attaches to the one before it (C2-L-047).
 */
enum Attachment: string
{
    case Preceding = 'preceding';
    case None = 'none';
}
