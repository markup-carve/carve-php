<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension\View;

/**
 * Where a heading stands, which decides whether it may win its text.
 *
 * @internal
 */
enum IndexHeadingPlace
{
    case Body;

    case Note;

    /**
     * In a note whose key its file already has: only the readonly resolver reads it, in file order.
     */
    case RepeatedNote;

    case Extension;
}
