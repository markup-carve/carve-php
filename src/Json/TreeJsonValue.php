<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Json;

use MarkupCarve\Carve\Ast\Node\Document;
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
        $value = DeepJson::decode(Carve::encodeTree($tree));

        return $value instanceof stdClass ? $value : new stdClass();
    }
}
