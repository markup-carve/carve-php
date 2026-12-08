<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

/**
 * The three authored spellings of a link or image reference.
 *
 * @internal
 */
enum ReferenceForm: string
{
    case Full = 'full';
    case Collapsed = 'collapsed';
    case Shortcut = 'shortcut';
}
