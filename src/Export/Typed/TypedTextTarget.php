<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Export\Typed;

/**
 * The two targets of the text export: plain text, and text styled for a terminal.
 *
 * @internal
 */
enum TypedTextTarget: string
{
    case Plain = 'plain';
    case Ansi = 'ansi';
}
