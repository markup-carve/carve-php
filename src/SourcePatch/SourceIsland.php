<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\SourcePatch;

/**
 * @internal
 */
enum SourceIsland
{
    case Text;
    case Row;
    case Block;
}
