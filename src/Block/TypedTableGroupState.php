<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Block;

/**
 * Open pipe-table sections while their rows and comments are assigned.
 *
 * @internal
 */
final class TypedTableGroupState
{
    /**
     * @var list<\MarkupCarve\Carve\Ast\Generated\TableRow|\MarkupCarve\Carve\Ast\Generated\Comment>
     */
    public array $head = [];

    /**
     * @var list<\MarkupCarve\Carve\Ast\Generated\TableRow|\MarkupCarve\Carve\Ast\Generated\Comment>
     */
    public array $body = [];

    /**
     * @var list<\MarkupCarve\Carve\Ast\Generated\TableRow|\MarkupCarve\Carve\Ast\Generated\Comment>
     */
    public array $foot = [];

    /**
     * @var list<\MarkupCarve\Carve\Ast\Generated\Comment>
     */
    public array $pendingComments = [];

    /**
     * @var list<\MarkupCarve\Carve\Ast\Generated\Comment>
     */
    public array $trailing = [];

    public int $width = 0;

    public int $rowIndex = 0;

    public ?TableItem $lastRow = null;
}
