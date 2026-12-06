<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Merge;

/**
 * A member or sibling one revision does not have, distinct from a JSON `null`.
 *
 * @internal
 */
enum Absent
{
    case Value;
}
