<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

/**
 * What a `LiveConstruct` is.
 *
 * @internal
 */
enum LivePart
{
    case Attribute;
    case Raw;
    case Code;
    case Target;
    case Node;
}
