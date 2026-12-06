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

    public bool $hasDefinition = false;

    public bool $hasInclude = false;

    public bool $hasSnippetUse = false;

    public bool $hasSnippetDefinition = false;

    private TypedLeafFactory $leaves;

    /**
     * @var list<\MarkupCarve\Carve\Block\TypedFrameBuilder>
     */
    private array $stack = [];

    public function __construct(private string $source, bool $positions = true)
    {
        $this->leaves = new TypedLeafFactory($source, $positions);
    }

    public function enter(Frame $frame, Frame $parent): void
    {
        if (
            !in_array($frame->kind, [
                Frame::DOCUMENT, Frame::QUOTE, Frame::FOOTNOTE, Frame::LIST,
                Frame::ITEM, Frame::DLIST, Frame::DESC, Frame::DIV,
            ], true)
        ) {
            throw new LogicException('Typed container closure is not implemented');
        }
        $frame->handle = new TypedFrameBuilder($frame);
        $this->stack[] = $frame->handle;
        if ($frame->kind === Frame::FOOTNOTE) {
            $this->hasDefinition = true;
        }
    }

    public function leaf(Frame $frame, Frame $parent): void
    {
        $builder = $parent->handle;
        if (!$builder instanceof TypedFrameBuilder) {
            throw new LogicException('Typed parent frame is missing');
        }
        $builder->children[] = $this->leaves->create($frame);
        if ($frame->kind === Frame::LINK_DEF || $frame->kind === Frame::ABBR_DEF) {
            $this->hasDefinition = true;
        } elseif ($frame->kind === Frame::INCLUDE) {
            $this->hasInclude = true;
        } elseif ($frame->kind === Frame::SNIPPET_USE) {
            $this->hasSnippetUse = true;
        } elseif ($frame->kind === Frame::SNIPPET_DEF) {
            $this->hasSnippetDefinition = true;
        }
    }

    public function exit(Frame $frame): void
    {
        $builder = array_pop($this->stack);
        if (!$builder instanceof TypedFrameBuilder || $builder->frame !== $frame) {
            throw new LogicException('Typed container closure is not implemented');
        }
        if ($frame->kind === Frame::DOCUMENT) {
            $this->root = new Document($this->leaves->blockChildren($builder->children), '2.0', strlen($this->source));

            return;
        }
        $parent = $this->stack[count($this->stack) - 1] ?? null;
        if ($parent === null) {
            throw new LogicException('Typed parent frame is missing');
        }
        $parent->children[] = $this->leaves->container($frame, $builder->children);
    }

    public function caption(Frame $caption, Frame $parent, Frame $target): void
    {
        throw new LogicException('Typed caption closure is not implemented');
    }
}
