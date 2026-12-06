<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\ReversiblePatch;

use stdClass;

/**
 * A node found anywhere in an encoded tree, for moves between parents.
 *
 * @internal
 */
final readonly class LocatedNode
{
    public function __construct(public string $path, public stdClass $value, public string $key, public string $type)
    {
    }

    public function parent(): string
    {
        return substr($this->path, 0, (int)strrpos($this->path, '/'));
    }
}
