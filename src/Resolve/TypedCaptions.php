<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Resolve;

use MarkupCarve\Carve\Ast\Node as AstNode;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Block\Frame;
use MarkupCarve\Carve\Block\TypedFrameBuilder;
use MarkupCarve\Carve\Utf8;

/**
 * C2-H-149, C2-H-150, C2-H-170: caption numbers per sequence key in document order, a block before the blocks
 * inside it, footnote bodies after the body in note order. Numbers land on the paired caption builders.
 *
 * @internal
 */
final class TypedCaptions
{
    /**
     * Ids a cross-reference can reach through a numbered caption, first one wins.
     *
     * @var array<string, string>
     */
    public array $xrefIds = [];

    /**
     * @var array<string, int>
     */
    private array $sequence = [];

    /**
     * @param array<int, list<\MarkupCarve\Carve\Resolve\TypedContent>> $byOwner
     * @param array<string, string> $symbols
     */
    public function __construct(private array $byOwner, private array $symbols)
    {
    }

    /**
     * @param list<\MarkupCarve\Carve\Block\TypedFrameBuilder|\MarkupCarve\Carve\Ast\Node> $body
     * @param list<\MarkupCarve\Carve\Block\TypedFrameBuilder> $notes
     */
    public function number(array $body, array $notes): void
    {
        foreach ([...$body, ...$notes] as $block) {
            $this->block($block, false, false);
        }
    }

    /**
     * @param \MarkupCarve\Carve\Block\TypedFrameBuilder|\MarkupCarve\Carve\Ast\Node $item
     * @param bool $owned Inside a block whose caption has a number mark (C2-H-151).
     * @param bool $panel A panel of a figure group, which takes no number (C2-H-066).
     */
    private function block(TypedFrameBuilder|AstNode $item, bool $owned, bool $panel): void
    {
        if ($item instanceof AstNode || $item->frame->kind === Frame::SNIPPET_DEF) {
            return;
        }
        $contents = $this->byOwner[spl_object_id($item)] ?? [];
        $mark = $this->mark($contents);
        if ($mark !== null) {
            if (!$panel) {
                $mark[0]->f['n'] = $this->next(Resolver::labelKey($mark[1], $this->symbols));
                $this->target($item);
            }
            $owned = true;
        }
        foreach ($contents as $content) {
            if (!$content->caption) {
                $this->math($content->nodes, $owned);
            }
        }
        $figure = $this->nodeType($item->frame) === NodeType::FigureGroup;
        foreach ($item->children as $child) {
            $isPanel = $figure && $this->isPanel($child);
            if ($isPanel && $mark !== null && $child instanceof TypedFrameBuilder) {
                $this->target($child);
            }
            $this->block($child, $owned, $isPanel);
        }
        foreach ($contents as $content) {
            if ($content->caption) {
                $this->math($content->nodes, $owned);
            }
        }
    }

    /**
     * The caption number mark and the label before it (C2-B-207).
     *
     * @param list<\MarkupCarve\Carve\Resolve\TypedContent> $contents
     *
     * @return array{0: \MarkupCarve\Carve\Node, 1: list<\MarkupCarve\Carve\Node>}|null
     */
    private function mark(array $contents): ?array
    {
        foreach ($contents as $content) {
            if (!$content->caption) {
                continue;
            }
            $before = [];
            foreach ($content->nodes as $inline) {
                if ($inline->type === NodeType::CaptionNumber->value) {
                    return [$inline, $before];
                }
                $before[] = $inline;
            }
        }

        return null;
    }

    /**
     * @param array<\MarkupCarve\Carve\Node> $nodes
     * @param bool $owned
     */
    private function math(array $nodes, bool $owned): void
    {
        foreach ($nodes as $node) {
            $prefix = $node->f['numberPrefix'] ?? null;
            if ($node->type === NodeType::Math->value && is_string($prefix)) {
                unset($node->f['number']);
                if (!$owned && ($node->f['display'] ?? false) === true) {
                    $node->f['number'] = $this->next($prefix);
                }
            }
            if ($node->children !== null) {
                $this->math($node->children, $owned);
            }
        }
    }

    private function isPanel(TypedFrameBuilder|AstNode $child): bool
    {
        if ($child instanceof AstNode) {
            return $child->type() === NodeType::Table;
        }
        $type = $this->nodeType($child->frame);
        if ($type === NodeType::Table) {
            return true;
        }

        return $child->caption !== null
            && in_array($type, [NodeType::Paragraph, NodeType::CodeBlock, NodeType::BlockQuote], true);
    }

    private function nodeType(Frame $frame): ?NodeType
    {
        return match ($frame->kind) {
            Frame::PARAGRAPH, Frame::ATTR_PARAGRAPH => NodeType::Paragraph,
            Frame::CODE => NodeType::CodeBlock,
            Frame::QUOTE => NodeType::BlockQuote,
            Frame::TABLE => NodeType::Table,
            default => NodeType::tryFrom($frame->node),
        };
    }

    private function target(TypedFrameBuilder $block): void
    {
        $id = $block->frame->kind === Frame::INCLUDE ? null : $block->frame->attrs?->id;
        if ($id !== null) {
            $id = Utf8::repairIfNeeded($id);
            $this->xrefIds[Resolver::nfc($id)] ??= $id;
        }
    }

    private function next(string $key): int
    {
        $this->sequence[$key] = ($this->sequence[$key] ?? 0) + 1;

        return $this->sequence[$key];
    }
}
