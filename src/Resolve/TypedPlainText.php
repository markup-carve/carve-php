<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Resolve;

use MarkupCarve\Carve\Ast\Generated\Abbreviation;
use MarkupCarve\Carve\Ast\Generated\Autolink;
use MarkupCarve\Carve\Ast\Generated\CaptionNumber;
use MarkupCarve\Carve\Ast\Generated\Code;
use MarkupCarve\Carve\Ast\Generated\Delete;
use MarkupCarve\Carve\Ast\Generated\Emphasis;
use MarkupCarve\Carve\Ast\Generated\HardBreak;
use MarkupCarve\Carve\Ast\Generated\Highlight;
use MarkupCarve\Carve\Ast\Generated\Image;
use MarkupCarve\Carve\Ast\Generated\InlineExtension;
use MarkupCarve\Carve\Ast\Generated\Insert;
use MarkupCarve\Carve\Ast\Generated\Link;
use MarkupCarve\Carve\Ast\Generated\LiteralInline;
use MarkupCarve\Carve\Ast\Generated\Math;
use MarkupCarve\Carve\Ast\Generated\Mention;
use MarkupCarve\Carve\Ast\Generated\NonBreakingSpace;
use MarkupCarve\Carve\Ast\Generated\Ruby;
use MarkupCarve\Carve\Ast\Generated\SmallCaps;
use MarkupCarve\Carve\Ast\Generated\SmartPunctuation;
use MarkupCarve\Carve\Ast\Generated\SoftBreak;
use MarkupCarve\Carve\Ast\Generated\Span;
use MarkupCarve\Carve\Ast\Generated\Strike;
use MarkupCarve\Carve\Ast\Generated\Strong;
use MarkupCarve\Carve\Ast\Generated\Subscript;
use MarkupCarve\Carve\Ast\Generated\Superscript;
use MarkupCarve\Carve\Ast\Generated\Tag;
use MarkupCarve\Carve\Ast\Generated\Text;
use MarkupCarve\Carve\Ast\Generated\Underline;
use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\NodeType;

/**
 * Plain text of readonly inline content as heading ids read it: smart punctuation as its glyph, no symbol table.
 *
 * @internal
 */
final class TypedPlainText
{
    /**
     * @param list<\MarkupCarve\Carve\Ast\InlineContent> $children
     */
    public function of(array $children): string
    {
        $plain = '';
        foreach ($children as $child) {
            $plain .= $this->value($child) ?? $this->wrapped($child);
        }

        return $plain;
    }

    private function value(InlineContent $node): ?string
    {
        return match (true) {
            $node instanceof Text, $node instanceof Code, $node instanceof LiteralInline,
            $node instanceof Math => $node->value,
            $node instanceof SoftBreak, $node instanceof HardBreak => ' ',
            $node instanceof NonBreakingSpace => "\u{00A0}",
            $node instanceof Image => $node->alt ?? '',
            $node instanceof Abbreviation => $node->key,
            $node instanceof Mention => '@' . $node->target,
            $node instanceof Tag => '#' . $node->name,
            $node instanceof SmartPunctuation => $node->glyph,
            $node instanceof Autolink => $node->text ?? $node->href,
            $node instanceof CaptionNumber => $node->n === null ? '' : (string)$node->n,
            default => null,
        };
    }

    private function wrapped(InlineContent $node): string
    {
        return match ($node->type()) {
            NodeType::FootnoteRef, NodeType::InlineFootnote, NodeType::Xref, NodeType::RawInline,
            NodeType::CriticComment, NodeType::Comment, NodeType::CitationGroup, NodeType::Symbol,
            NodeType::SnippetUse => '',
            NodeType::Ruby => $node instanceof Ruby ? $this->ruby($node) : '',
            NodeType::InlineExtension => $node instanceof InlineExtension && $node->name !== 'index'
                ? $this->of($node->children) : '',
            default => $this->of($this->children($node)),
        };
    }

    /**
     * @return list<\MarkupCarve\Carve\Ast\InlineContent>
     */
    private function children(InlineContent $node): array
    {
        $wrapper = $node instanceof Emphasis || $node instanceof Strong || $node instanceof Underline
            || $node instanceof Strike || $node instanceof Highlight || $node instanceof Superscript
            || $node instanceof Subscript || $node instanceof Insert || $node instanceof Delete
            || $node instanceof Span || $node instanceof SmallCaps || $node instanceof Link;

        return $wrapper ? $node->children : [];
    }

    private function ruby(Ruby $ruby): string
    {
        $out = '';
        foreach ($ruby->pairs as $pair) {
            $out .= $this->of($pair->base) . '(' . $this->of($pair->annotation) . ')';
        }

        return $out;
    }
}
