<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Block;

/**
 * Children accumulated while a block frame is open. The public node is made at close.
 *
 * @internal
 */
final class TypedFrameBuilder
{
    /**
     * @var list<\MarkupCarve\Carve\Ast\Node|\MarkupCarve\Carve\Block\TypedFrameBuilder>
     */
    public array $children = [];

    public ?Frame $caption = null;

    public function __construct(public Frame $frame, public bool $hardBreaks = false)
    {
    }
}
