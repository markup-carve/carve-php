<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

/**
 * What the text behind its last `[` reads as so far.
 *
 * @internal
 */
enum PendingLabel
{
    case None;
    case Open;
    case Caret;
    case Key;
}
