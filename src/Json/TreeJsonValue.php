<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Json;

use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Carve;
use stdClass;

/**
 * Internal engine type.
 *
 * @internal
 */
final class TreeJsonValue
{
    /**
     * The JSON value of `Carve::encodeTree()`, for the `jsonSerialize()` of a result that holds a tree.
     */
    public function of(Document $tree): stdClass
    {
        $value = json_decode(Carve::encodeTree($tree), false, 100000, JSON_THROW_ON_ERROR);

        return $value instanceof stdClass ? $value : new stdClass();
    }
}
