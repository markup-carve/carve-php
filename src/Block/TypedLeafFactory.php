<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Block;

use LogicException;
use MarkupCarve\Carve\Ast\BlockContent;
use MarkupCarve\Carve\Ast\Generated\BlockQuote;
use MarkupCarve\Carve\Ast\Generated\Comment;
use MarkupCarve\Carve\Ast\Generated\DefinitionTerm;
use MarkupCarve\Carve\Ast\Generated\Footnote;
use MarkupCarve\Carve\Ast\Generated\Frontmatter;
use MarkupCarve\Carve\Ast\Generated\Heading;
use MarkupCarve\Carve\Ast\Generated\Paragraph;
use MarkupCarve\Carve\Ast\Generated\RawBlock;
use MarkupCarve\Carve\Ast\Generated\ThematicBreak;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Ast\Value\Position;
use MarkupCarve\Carve\Json\TreeEncoder;

/**
 * Creates closed leaf nodes directly from block frames. The frame remains the mutable parse builder.
 *
 * @internal
 */
final class TypedLeafFactory
{
    private ?TreeEncoder $positions;

    public function __construct(private string $source, bool $withPositions = true)
    {
        $this->positions = $withPositions ? TreeEncoder::positions($source) : null;
    }

    public function create(Frame $frame): BlockContent
    {
        return match ($frame->kind) {
            Frame::THEMATIC => new ThematicBreak(
                attrs: $this->attributes($frame),
                pos: $this->position($frame),
                lang: $frame->attrs?->lang,
            ),
            Frame::FRONTMATTER => new Frontmatter(
                format: $frame->value,
                value: NodeFactory::v($this->body($frame)),
                attrs: $this->attributes($frame),
                pos: $this->position($frame),
                lang: $frame->attrs?->lang,
            ),
            Frame::COMMENT_LINE => new Comment(
                form: 'line',
                value: NodeFactory::v($frame->value),
                attrs: $this->attributes($frame),
                pos: $this->position($frame),
                lang: $frame->attrs?->lang,
            ),
            Frame::COMMENT_BLOCK => new Comment(
                form: 'block',
                value: NodeFactory::v($this->commentBody($frame)),
                attrs: $this->attributes($frame),
                pos: $this->position($frame),
                lang: $frame->attrs?->lang,
            ),
            Frame::CODE => $this->rawBlock($frame),
            default => throw new LogicException('Frame kind cannot close as a typed leaf'),
        };
    }

    /**
     * The inline pass supplies the generated children before this block subtree closes.
     *
     * @param \MarkupCarve\Carve\Block\Frame $frame
     * @param list<\MarkupCarve\Carve\Ast\InlineContent> $children
     *
     * @throws \LogicException
     */
    public function inlineParent(Frame $frame, array $children): Paragraph|Heading|DefinitionTerm
    {
        return match ($frame->kind) {
            Frame::PARAGRAPH, Frame::ATTR_PARAGRAPH => new Paragraph(
                children: $children,
                attrs: $this->attributes($frame),
                pos: $this->position($frame),
                lang: $frame->attrs?->lang,
                role: $frame->role,
            ),
            Frame::HEADING => new Heading(
                children: $children,
                level: $frame->level,
                attrs: $this->attributes($frame),
                pos: $this->position($frame),
                lang: $frame->attrs?->lang,
            ),
            Frame::TERM => new DefinitionTerm(
                children: $children,
                attrs: $this->attributes($frame),
                pos: $this->position($frame),
                lang: $frame->attrs?->lang,
            ),
            default => throw new LogicException('Frame kind cannot close as a typed inline parent'),
        };
    }

    /**
     * @param \MarkupCarve\Carve\Block\Frame $frame
     * @param list<\MarkupCarve\Carve\Ast\BlockContent> $children
     *
     * @throws \LogicException
     */
    public function container(Frame $frame, array $children): BlockQuote|Footnote
    {
        return match ($frame->kind) {
            Frame::QUOTE => new BlockQuote(
                children: $children,
                attrs: $this->attributes($frame),
                pos: $this->position($frame),
                lang: $frame->attrs?->lang,
            ),
            Frame::FOOTNOTE => new Footnote(
                children: $children,
                key: NodeFactory::v($frame->value),
                namespace: 'footnote',
                attrs: $this->attributes($frame),
                pos: $this->position($frame),
                lang: $frame->attrs?->lang,
            ),
            default => throw new LogicException('Frame kind cannot close as a typed container'),
        };
    }

    private function rawBlock(Frame $frame): RawBlock
    {
        if ($frame->raw === null || $frame->delimited !== '') {
            throw new LogicException('Only raw code frames close as raw blocks');
        }

        return new RawBlock(
            format: $frame->raw,
            value: NodeFactory::v($this->body($frame)),
            attrs: $this->attributes($frame),
            pos: $this->position($frame),
            lang: $frame->attrs?->lang,
        );
    }

    private function attributes(Frame $frame): ?Attributes
    {
        return $frame->attrs?->finishTyped();
    }

    private function position(Frame $frame): ?Position
    {
        return $this->positions?->typedPosition($frame->start, $frame->end);
    }

    private function body(Frame $frame): string
    {
        $parts = [];
        $count = count($frame->spans);
        for ($at = 0; $at < $count; $at += 2) {
            $parts[] = substr($this->source, $frame->spans[$at], $frame->spans[$at + 1] - $frame->spans[$at]);
        }

        return $parts === [] ? '' : implode("\n", $parts) . "\n";
    }

    private function commentBody(Frame $frame): string
    {
        $body = $this->body($frame);

        return $body === '' ? '' : substr($body, 0, -1);
    }
}
