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
    case Text;
}
