<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension\View;

use MarkupCarve\Carve\Ast\Generated\ListNode;

/**
 * The list of one heading window, the budget it costs, and how many entries it holds.
 *
 * @internal
 */
final class TocPlan
{
    /**
     * Whether a placement holds the list itself already.
     */
    public bool $placed = false;

    public function __construct(public readonly ?ListNode $list, public readonly int $cost, public readonly int $entries)
    {
    }
}
