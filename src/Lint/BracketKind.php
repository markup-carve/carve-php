<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Lint;

/**
 * What an opening bracket starts, for the scan behind `comment-in-reference-label`.
 *
 * @internal
 */
enum BracketKind
{
    case Label;
    case Note;
    case Extension;
    case Pair;

    // A caret bracket that is an ordinary one only while a note holds it (C2-I-089).
    case Held;
    case Text;
}
