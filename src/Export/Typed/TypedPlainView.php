<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Export\Typed;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Image;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Json\TypedDepth;
use WeakMap;

/**
 * A plain export can read an inert readonly tree without materializing its resolved view.
 *
 * @internal
 */
final class TypedPlainView
{
    /**
     * @var \WeakMap<\MarkupCarve\Carve\Ast\Node, true>
     */
    private WeakMap $seen;

    private bool $needsResolution = false;

    public function canRead(Document $doc): bool
    {
        $this->seen = new WeakMap();
        $this->needsResolution = false;
        // This walk also retains the depth and extension-slot checks of the resolved path.
        (new TypedDepth())->visit($doc, $this->check(...));

        return $this->isInert();
    }

    private function isInert(): bool
    {
        return !$this->needsResolution;
    }

    private function check(Node $node): void
    {
        if ($this->needsResolution) {
            return;
        }
        if (!$this->inert($node) || (!$node instanceof Text && isset($this->seen[$node]))) {
            $this->needsResolution = true;

            return;
        }
        if (!$node instanceof Text) {
            $this->seen[$node] = true;
        }
    }

    private function inert(Node $node): bool
    {
        return match ($node->type()) {
            NodeType::Document, NodeType::Paragraph, NodeType::Heading,
            NodeType::ListNode, NodeType::ListItem,
            NodeType::Table, NodeType::TableHead, NodeType::TableBody, NodeType::TableFoot,
            NodeType::TableRow, NodeType::TableCell, NodeType::TableColumn, NodeType::CellParagraph,
            NodeType::Text, NodeType::SoftBreak, NodeType::HardBreak,
            NodeType::Emphasis, NodeType::Strong, NodeType::Code,
            NodeType::Span, NodeType::Autolink, NodeType::NonBreakingSpace,
            NodeType::SmartPunctuation, NodeType::Mention, NodeType::Tag,
            NodeType::Underline, NodeType::Strike, NodeType::Highlight,
            NodeType::Insert, NodeType::Delete, NodeType::Subscript, NodeType::Superscript,
            NodeType::BlockQuote, NodeType::CodeBlock, NodeType::ThematicBreak,
            NodeType::Div, NodeType::FigureGroup, NodeType::Caption,
            NodeType::LineBlock, NodeType::Line => true,
            NodeType::Link => $node instanceof Link && $node->key === null,
            NodeType::Image => $node instanceof Image && $node->key === null,
            default => false,
        };
    }
}
