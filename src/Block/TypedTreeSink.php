<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Block;

use LogicException;
use MarkupCarve\Carve\Ast\Generated\Document;

/**
 * Direct readonly construction from block callbacks. Unsupported frame kinds are deliberately
 * refused until their typed closure path is implemented; callers must never receive a partial tree.
 *
 * @internal
 */
final class TypedTreeSink implements Sink
{
    public ?Document $root = null;

    private TypedLeafFactory $leaves;

    public function __construct(private string $source, bool $positions = true)
    {
        $this->leaves = new TypedLeafFactory($source, $positions);
    }

    public function enter(Frame $frame, Frame $parent): void
    {
        if ($frame->kind !== Frame::DOCUMENT) {
            throw new LogicException('Typed container closure is not implemented');
        }
        $frame->handle = new TypedFrameBuilder($frame);
    }

    public function leaf(Frame $frame, Frame $parent): void
    {
        $builder = $parent->handle;
        if (!$builder instanceof TypedFrameBuilder) {
            throw new LogicException('Typed parent frame is missing');
        }
        $builder->children[] = $this->leaves->create($frame);
    }

    public function exit(Frame $frame): void
    {
        $builder = $frame->handle;
        if (!$builder instanceof TypedFrameBuilder || $frame->kind !== Frame::DOCUMENT) {
            throw new LogicException('Typed container closure is not implemented');
        }
        $this->root = new Document($builder->children, '2.0', strlen($this->source));
    }

    public function caption(Frame $caption, Frame $parent, Frame $target): void
    {
        throw new LogicException('Typed caption closure is not implemented');
    }
}
