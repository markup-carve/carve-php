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

    /**
     * Whether a text can spell the construct with nothing else in it.
     */
    public function isSpellable(): bool
    {
        return $this === self::Attribute || $this === self::Raw || $this === self::Target;
    }
}
