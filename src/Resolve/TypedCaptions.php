<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Resolve;

use MarkupCarve\Carve\Ast\Node as AstNode;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Block\Frame;
use MarkupCarve\Carve\Block\TypedFrameBuilder;
use MarkupCarve\Carve\Inline\InlineBuilder;
use MarkupCarve\Carve\Utf8;
use function in_array;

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
     * @param array{0: string, 1: string, 2: string, 3: string, 4: string}|null $quotes
     */
    public function __construct(private array $byOwner, private array $symbols, private ?array $quotes)
    {
    }

    /**
     * @param list<\MarkupCarve\Carve\Block\TypedFrameBuilder|\MarkupCarve\Carve\Ast\Node> $body
     * @param list<\MarkupCarve\Carve\Block\TypedFrameBuilder> $notes
     */
    public function number(array $body, array $notes): void
    {
        foreach ([$body, ...array_column($notes, 'children')] as $blocks) {
            foreach ($blocks as $block) {
                $this->block($block, false, false);
            }
        }
    }

    /**
     * @param \MarkupCarve\Carve\Block\TypedFrameBuilder|\MarkupCarve\Carve\Ast\Node $item
     * @param bool $owned Inside a block whose caption has a number mark (C2-H-151).
     * @param bool $panel A panel of a figure group, which takes no number (C2-H-066).
     */
    private function block(TypedFrameBuilder|AstNode $item, bool $owned, bool $panel): void
    {
        // A definition an include brings is numbered as a note, not where it stands (C2-H-150).
        if ($item instanceof AstNode || $item->kind === Frame::SNIPPET_DEF || $item->kind === Frame::FOOTNOTE) {
            return;
        }
        $contents = $this->byOwner[spl_object_id($item)] ?? [];
        $mark = $this->mark($contents);
        if ($mark !== null) {
            if (!$panel) {
                $mark[0]->number = $this->next(Resolver::labelKey($mark[1], $this->symbols, $this->quotes));
                $this->target($item);
            }
            $owned = true;
        }
        $figure = $item->nodeType() === NodeType::FigureGroup;
        foreach ($item->children as $child) {
            $isPanel = $figure && $this->isPanel($child);
            if ($isPanel && $mark !== null && $child instanceof TypedFrameBuilder) {
                $this->target($child);
            }
            $this->block($child, $owned, $isPanel);
        }
        foreach ($item->expansion->children ?? [] as $child) {
            $this->block($child, $owned, false);
        }
    }

    /**
     * The caption number mark and the label before it (C2-B-207).
     *
     * @param list<\MarkupCarve\Carve\Resolve\TypedContent> $contents
     *
     * @return array{
     *     0: \MarkupCarve\Carve\Inline\InlineBuilder,
     *     1: list<\MarkupCarve\Carve\Inline\InlineBuilder|\MarkupCarve\Carve\Ast\InlineContent>,
     * }|null
     */
    private function mark(array $contents): ?array
    {
        foreach ($contents as $content) {
            if (!$content->caption) {
                continue;
            }
            $before = [];
            foreach ($content->nodes as $inline) {
                if ($inline instanceof InlineBuilder && $inline->kind === NodeType::CaptionNumber) {
                    return [$inline, $before];
                }
                $before[] = $inline;
            }
        }

        return null;
    }

    private function isPanel(TypedFrameBuilder|AstNode $child): bool
    {
        if ($child instanceof AstNode) {
            return $child->type() === NodeType::Table;
        }
        $type = $child->nodeType();
        if ($type === NodeType::Table) {
            return true;
        }

        return $child->caption !== null
            && in_array($type, [NodeType::Paragraph, NodeType::CodeBlock, NodeType::BlockQuote], true);
    }

    private function target(TypedFrameBuilder $block): void
    {
        $id = $block->kind === Frame::INCLUDE ? null : $block->authoredId();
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
