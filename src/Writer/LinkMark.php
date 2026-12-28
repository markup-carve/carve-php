<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

/**
 * What takes the backslash in a link or an image: the opening bracket, the closing one where the opening one belongs to a
 * node of the tree, or the `!` of an image where the rest is a link of the tree.
 *
 * @internal
 */
enum LinkMark
{
    case Open;
    case Close;
    case Bang;
}
