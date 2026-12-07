<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension\View;

use MarkupCarve\Carve\Ast\Generated\ListNode;

/**
 * The list of one heading window, the budget it costs, and how many entries it holds.
 *
 * @internal
 */
final readonly class TocPlan
{
    public function __construct(public ?ListNode $list, public int $cost, public int $entries)
    {
    }
}
