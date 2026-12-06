<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Resolve;

use MarkupCarve\Carve\Ast\Node as AstNode;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Block\Frame;
use MarkupCarve\Carve\Block\TypedFrameBuilder;
use MarkupCarve\Carve\Block\TypedLeafFactory;
use MarkupCarve\Carve\Inline\Scanner;
use MarkupCarve\Carve\Utf8;

/**
 * Pairs every inline content of the open tree in document order (title, children, caption) and collects the ids
 * authored anywhere in it, so resolution runs before any inline content closes.
 *
 * @internal
 */
final class TypedContentCollector
{
    /**
     * Authored ids in the whole document (C2-H-024).
     *
     * @var array<string, true>
     */
    public array $taken = [];

    /**
     * The contents of each block, by object id.
     *
     * @var array<int, list<\MarkupCarve\Carve\Resolve\TypedContent>>
     */
    public array $byOwner = [];

    public function __construct(private TypedLeafFactory $leaves)
    {
    }

    /**
     * @return list<\MarkupCarve\Carve\Resolve\TypedContent>
     */
    public function collect(TypedFrameBuilder|AstNode $item): array
    {
        $out = [];
        $this->visit($item, $out);

        return $out;
    }

    /**
     * @param \MarkupCarve\Carve\Block\TypedFrameBuilder|\MarkupCarve\Carve\Ast\Node $item
     * @param list<\MarkupCarve\Carve\Resolve\TypedContent> $out
     */
    private function visit(TypedFrameBuilder|AstNode $item, array &$out): void
    {
        if ($item instanceof AstNode) {
            $this->reserveClosed($item);

            return;
        }
        $frame = $item->frame;
        $this->reserveFrame($frame);
        // C2-N-090: a snippet definition renders nothing; its content stays out of numbering and resolution.
        if ($frame->kind === Frame::SNIPPET_DEF) {
            return;
        }
        $hard = $item->hardBreaks ? Scanner::HARD_BREAKS : 0;
        if ($item->holdsInline()) {
            $this->add($out, $item, $frame->spans, $hard);
        } elseif ($item->leaf && $item->closed !== null) {
            $this->reserveClosed($item->closed);
        } elseif ($item->leaf) {
            $this->leafContents($item, $out);
        } elseif ($frame->title !== null && $frame->kind === Frame::DIV) {
            $this->add($out, $item, $frame->title, 0);
        }
        foreach ($item->children as $child) {
            $this->visit($child, $out);
        }
        if ($item->caption !== null) {
            $this->add($out, $item, $item->caption->spans, $hard | Scanner::CAPTION, true);
        }
    }

    /**
     * @param \MarkupCarve\Carve\Block\TypedFrameBuilder $leaf
     * @param list<\MarkupCarve\Carve\Resolve\TypedContent> $out
     */
    private function leafContents(TypedFrameBuilder $leaf, array &$out): void
    {
        $frame = $leaf->frame;
        if ($frame->kind === Frame::LINE_BLOCK) {
            for ($at = 0, $count = count($frame->spans); $at + 1 < $count; $at += 2) {
                if ($frame->spans[$at + 1] > $frame->spans[$at]) {
                    $this->add($out, $leaf, [$frame->spans[$at], $frame->spans[$at + 1]], Scanner::LINE_BLOCK);
                }
            }

            return;
        }
        foreach ($frame->rows as $row) {
            if (!$row->isRow) {
                continue;
            }
            $this->reserveAttrs($row->attrs);
            foreach ($row->cells as $cell) {
                $this->reserveAttrs($cell->attrs);
                if ($cell->joined) {
                    for ($at = 0, $count = count($cell->lines); $at + 1 < $count; $at += 2) {
                        $this->add($out, $leaf, [$cell->lines[$at], $cell->lines[$at + 1]], Scanner::CELL);
                    }
                } elseif ($cell->ce > $cell->cs) {
                    $this->add($out, $leaf, [$cell->cs, $cell->ce], Scanner::CELL);
                }
            }
        }
    }

    /**
     * @param list<\MarkupCarve\Carve\Resolve\TypedContent> $out
     * @param \MarkupCarve\Carve\Block\TypedFrameBuilder $owner
     * @param array<int> $spans
     * @param bool $caption
     * @param int $mode
     */
    private function add(array &$out, TypedFrameBuilder $owner, array $spans, int $mode, bool $caption = false): void
    {
        $nodes = $this->leaves->pair($spans, $mode);
        $this->reserveInline($nodes);
        $content = new TypedContent($nodes, $owner, $caption);
        $out[] = $content;
        $this->byOwner[spl_object_id($owner)][] = $content;
    }

    private function reserveFrame(Frame $frame): void
    {
        if ($frame->kind !== Frame::INCLUDE) {
            $this->reserveAttrs($frame->attrs);
        }
    }

    private function reserveAttrs(?Attrs $attrs): void
    {
        if ($attrs?->id !== null) {
            $this->taken[Utf8::repairIfNeeded($attrs->id)] = true;
        }
    }

    /**
     * @param array<\MarkupCarve\Carve\Node> $nodes
     */
    private function reserveInline(array $nodes): void
    {
        foreach ($nodes as $node) {
            $attrs = $node->f['attrs'] ?? null;
            if ($attrs instanceof Attrs) {
                $this->reserveAttrs($attrs);
            }
            if ($node->children !== null) {
                $this->reserveInline($node->children);
            }
        }
    }

    private function reserveClosed(AstNode $root): void
    {
        foreach ((new NodeWalker($root))->walk() as $node) {
            if ($node->type() === NodeType::IncludeNode) {
                continue;
            }
            $attrs = get_object_vars($node)['attrs'] ?? null;
            if ($attrs instanceof Attributes && $attrs->id !== null) {
                $this->taken[$attrs->id] = true;
            }
        }
    }
}
