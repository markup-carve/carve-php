<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Preservation;

use MarkupCarve\Carve\Ast\Enum\ParagraphRole;
use MarkupCarve\Carve\Ast\Generated\Caption;
use MarkupCarve\Carve\Ast\Generated\Comment;
use MarkupCarve\Carve\Ast\Generated\HardBreak;
use MarkupCarve\Carve\Ast\Generated\Image;
use MarkupCarve\Carve\Ast\Generated\Paragraph;
use MarkupCarve\Carve\Ast\Generated\SoftBreak;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\NodeType;

/**
 * Which caption blocks the HTML writer shows, and the one paragraph it writes inline in `<caption>`.
 *
 * @internal
 */
final class TableCaption
{
    public function visible(Node $node): bool
    {
        if (!$node instanceof Paragraph) {
            return !in_array($node->type(), [
                NodeType::Comment,
                NodeType::Frontmatter,
                NodeType::Footnote,
                NodeType::LinkReferenceDefinition,
                NodeType::AbbreviationDef,
                NodeType::SnippetDefinition,
                NodeType::CitationDefinition,
            ], true);
        }
        $comment = false;
        $content = false;
        foreach ($node->children as $child) {
            $comment = $comment || $child instanceof Comment;
            $content = $content || !($child instanceof Comment || $child instanceof SoftBreak || $child instanceof HardBreak);
        }

        return $node->children !== [] && (!$comment || $content);
    }

    /**
     * The single visible paragraph of a caption, unless it is a captioned or bare image paragraph.
     */
    public function inlineParagraph(Caption $caption): ?Paragraph
    {
        $single = null;
        foreach ($caption->children as $child) {
            if ($child instanceof Node && $this->visible($child)) {
                if ($single !== null) {
                    return null;
                }
                $single = $child;
            }
        }
        if (!$single instanceof Paragraph || $single->caption !== null || $this->bareImage($single)) {
            return null;
        }

        return $single;
    }

    private function bareImage(Paragraph $paragraph): bool
    {
        if ($paragraph->role !== ParagraphRole::Image || $paragraph->dir !== null) {
            return false;
        }
        foreach ($paragraph->children as $child) {
            if ($child instanceof Image && ($child->key === null || $child->src !== null)) {
                return true;
            }
        }

        return false;
    }
}
