<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use MarkupCarve\Carve\Ast\Value\Position;

/**
 * C2-T-054: the snippet use a placed copy of a render view came from, and the origin of the copy that use stands in.
 *
 * @internal
 */
final readonly class TypedViewOrigin
{
    public function __construct(public string $name, public ?Position $use, public ?TypedViewOrigin $parent)
    {
    }
}
