<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Lint;

/**
 * What an opening bracket starts, for the scan behind `comment-in-reference-label`.
 *
 * @internal
 */
enum BracketKind: string
{
    case Label = 'L';
    case Note = 'N';
    case Extension = 'X';
    case Pair = 'P';

    // A caret bracket that is an ordinary one only while a note holds it (C2-I-089).
    case Held = 'H';
    case Text = 'T';

    // An open pair that holds only space so far; only `HiddenText` tells it apart.
    case Blank = 'B';
}
