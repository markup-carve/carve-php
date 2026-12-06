<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Inline;

use LogicException;
use MarkupCarve\Carve\Ast\Generated\Abbreviation;
use MarkupCarve\Carve\Ast\Generated\Autolink;
use MarkupCarve\Carve\Ast\Generated\CaptionNumber;
use MarkupCarve\Carve\Ast\Generated\Code;
use MarkupCarve\Carve\Ast\Generated\Comment;
use MarkupCarve\Carve\Ast\Generated\CriticComment;
use MarkupCarve\Carve\Ast\Generated\Delete;
use MarkupCarve\Carve\Ast\Generated\Emphasis;
use MarkupCarve\Carve\Ast\Generated\FootnoteRef;
use MarkupCarve\Carve\Ast\Generated\HardBreak;
use MarkupCarve\Carve\Ast\Generated\Highlight;
use MarkupCarve\Carve\Ast\Generated\Image;
use MarkupCarve\Carve\Ast\Generated\InlineExtension;
use MarkupCarve\Carve\Ast\Generated\InlineFootnote;
use MarkupCarve\Carve\Ast\Generated\Insert;
use MarkupCarve\Carve\Ast\Generated\Link;
use MarkupCarve\Carve\Ast\Generated\LiteralInline;
use MarkupCarve\Carve\Ast\Generated\Math;
use MarkupCarve\Carve\Ast\Generated\Mention;
use MarkupCarve\Carve\Ast\Generated\NonBreakingSpace;
use MarkupCarve\Carve\Ast\Generated\RawInline;
use MarkupCarve\Carve\Ast\Generated\SmallCaps;
use MarkupCarve\Carve\Ast\Generated\SmartPunctuation;
use MarkupCarve\Carve\Ast\Generated\SnippetUse;
use MarkupCarve\Carve\Ast\Generated\SoftBreak;
use MarkupCarve\Carve\Ast\Generated\Span;
use MarkupCarve\Carve\Ast\Generated\Strike;
use MarkupCarve\Carve\Ast\Generated\Strong;
use MarkupCarve\Carve\Ast\Generated\Subscript;
use MarkupCarve\Carve\Ast\Generated\Superscript;
use MarkupCarve\Carve\Ast\Generated\Symbol;
use MarkupCarve\Carve\Ast\Generated\Tag;
use MarkupCarve\Carve\Ast\Generated\Text;
use MarkupCarve\Carve\Ast\Generated\Underline;
use MarkupCarve\Carve\Ast\Generated\Xref;
use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\Node as AstNode;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Ast\Value\Position;
use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Diagnostics\TypedFindings;
use MarkupCarve\Carve\Json\TreeEncoder;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Utf8;

/**
 * Closes the inline builders of one content into generated readonly nodes once pairing has finished.
 *
 * The scanner and finisher still pair on mutable builders; nothing outside the content being closed is copied.
 *
 * @internal
 */
final class TypedInlineFreezer
{
    public function __construct(
        private ?TreeEncoder $positions,
        private bool $repair = false,
        private ?TypedFindings $findings = null,
    ) {
    }

    /**
     * @param array<\MarkupCarve\Carve\Node> $nodes
     *
     * @return list<\MarkupCarve\Carve\Ast\InlineContent>
     */
    public function freezeAll(array $nodes): array
    {
        $out = [];
        foreach ($nodes as $node) {
            $out[] = $this->freeze($node);
        }

        return $out;
    }

    public function freeze(Node $node): InlineContent
    {
        $closed = $this->closed($node);
        $attrs = $node->f['attrs'] ?? null;
        if ($attrs instanceof Attrs && $attrs->id !== null && $closed instanceof AstNode) {
            $this->findings?->authoredNode($closed, $attrs, $node->start, $node->end);
        }

        return $closed;
    }

    private function closed(Node $node): InlineContent
    {
        return match ($this->kind($node)) {
            NodeType::Text => new Text(
                $this->string($node, 'value'),
                attrs: $this->attrs($node),
                pos: $this->pos($node),
                lang: $this->optString($node, 'lang'),
            ),
            NodeType::SoftBreak => new SoftBreak(pos: $this->pos($node)),
            NodeType::HardBreak => new HardBreak(attrs: $this->attrs($node), pos: $this->pos($node)),
            NodeType::NonBreakingSpace => new NonBreakingSpace(attrs: $this->attrs($node), pos: $this->pos($node)),
            NodeType::Emphasis, NodeType::Strong, NodeType::Underline, NodeType::Strike, NodeType::Highlight,
            NodeType::Superscript, NodeType::Subscript, NodeType::Insert, NodeType::Delete, NodeType::Span,
            NodeType::SmallCaps => $this->wrapper($node),
            NodeType::Code, NodeType::LiteralInline, NodeType::CriticComment, NodeType::RawInline, NodeType::Math,
            NodeType::Comment, NodeType::Symbol, NodeType::Tag, NodeType::CaptionNumber => $this->leaf($node),
            default => $this->reference($node),
        };
    }

    private function wrapper(Node $node): InlineContent
    {
        $children = $this->freezeAll($node->children ?? []);
        $attrs = $this->attrs($node);
        $pos = $this->pos($node);
        $lang = $this->optString($node, 'lang');

        return match ($this->kind($node)) {
            NodeType::Emphasis => new Emphasis($children, attrs: $attrs, pos: $pos, lang: $lang),
            NodeType::Strong => new Strong($children, attrs: $attrs, pos: $pos, lang: $lang),
            NodeType::Underline => new Underline($children, attrs: $attrs, pos: $pos, lang: $lang),
            NodeType::Strike => new Strike($children, attrs: $attrs, pos: $pos, lang: $lang),
            NodeType::Highlight => new Highlight($children, attrs: $attrs, pos: $pos, lang: $lang),
            NodeType::Superscript => new Superscript($children, attrs: $attrs, pos: $pos, lang: $lang),
            NodeType::Subscript => new Subscript($children, attrs: $attrs, pos: $pos, lang: $lang),
            NodeType::Insert => new Insert($children, attrs: $attrs, pos: $pos, lang: $lang),
            NodeType::Delete => new Delete($children, attrs: $attrs, pos: $pos, lang: $lang),
            NodeType::SmallCaps => new SmallCaps($children, attrs: $attrs, pos: $pos, lang: $lang),
            default => new Span($children, attrs: $attrs, pos: $pos, lang: $lang),
        };
    }

    private function leaf(Node $node): InlineContent
    {
        $attrs = $this->attrs($node);
        $pos = $this->pos($node);
        $lang = $this->optString($node, 'lang');

        return match ($this->kind($node)) {
            NodeType::Code => new Code($this->string($node, 'value'), attrs: $attrs, pos: $pos, lang: $lang),
            NodeType::LiteralInline => new LiteralInline($this->string($node, 'value'), attrs: $attrs, pos: $pos, lang: $lang),
            NodeType::CriticComment => new CriticComment($this->string($node, 'value'), attrs: $attrs, pos: $pos, lang: $lang),
            NodeType::RawInline => new RawInline(
                $this->string($node, 'format'),
                $this->string($node, 'value'),
                attrs: $attrs,
                pos: $pos,
                lang: $lang,
            ),
            NodeType::Math => new Math(
                $node->f['display'] === true,
                $this->string($node, 'value'),
                number: $this->optInt($node, 'number'),
                numberPrefix: $this->optString($node, 'numberPrefix'),
                attrs: $attrs,
                pos: $pos,
                lang: $lang,
            ),
            NodeType::Comment => new Comment($this->string($node, 'form'), $this->string($node, 'value'), pos: $pos),
            NodeType::Symbol => new Symbol($this->string($node, 'name'), attrs: $attrs, pos: $pos, lang: $lang),
            NodeType::Tag => new Tag($this->string($node, 'name'), attrs: $attrs, pos: $pos, lang: $lang),
            default => new CaptionNumber($this->optInt($node, 'n'), attrs: $attrs, pos: $pos, lang: $lang),
        };
    }

    private function reference(Node $node): InlineContent
    {
        return match ($this->kind($node)) {
            NodeType::Link => $this->link($node),
            NodeType::Image => $this->image($node),
            NodeType::Xref => new Xref(
                $this->string($node, 'key'),
                $this->string($node, 'namespace'),
                href: $this->optString($node, 'href'),
                display: $this->optString($node, 'display'),
                attrs: $this->attrs($node),
                pos: $this->pos($node),
                lang: $this->optString($node, 'lang'),
            ),
            NodeType::FootnoteRef => new FootnoteRef(
                $this->string($node, 'key'),
                $this->string($node, 'namespace'),
                number: $this->optInt($node, 'number'),
                attrs: $this->attrs($node),
                pos: $this->pos($node),
                lang: $this->optString($node, 'lang'),
            ),
            NodeType::InlineFootnote => new InlineFootnote(
                $this->freezeAll($node->children ?? []),
                number: $this->optInt($node, 'number'),
                attrs: $this->attrs($node),
                pos: $this->pos($node),
                lang: $this->optString($node, 'lang'),
            ),
            default => $this->named($node),
        };
    }

    private function named(Node $node): InlineContent
    {
        $attrs = $this->attrs($node);
        $pos = $this->pos($node);
        $lang = $this->optString($node, 'lang');

        return match ($this->kind($node)) {
            NodeType::Abbreviation => new Abbreviation(
                $this->string($node, 'key'),
                $this->string($node, 'namespace'),
                expansion: $this->optString($node, 'expansion'),
                attrs: $attrs,
                pos: $pos,
                lang: $lang,
            ),
            NodeType::Autolink => new Autolink(
                $this->string($node, 'href'),
                text: $this->optString($node, 'text'),
                attrs: $attrs,
                pos: $pos,
                lang: $lang,
            ),
            NodeType::Mention => new Mention(
                $this->string($node, 'target'),
                $this->string($node, 'kind'),
                label: $this->optString($node, 'label'),
                attrs: $attrs,
                pos: $pos,
                lang: $lang,
            ),
            NodeType::SmartPunctuation => new SmartPunctuation(
                $this->string($node, 'kind'),
                $this->string($node, 'source'),
                $this->string($node, 'glyph'),
                attrs: $attrs,
                pos: $pos,
                lang: $lang,
            ),
            NodeType::SnippetUse => new SnippetUse($this->string($node, 'name'), $this->string($node, 'mode'), pos: $pos),
            NodeType::InlineExtension => new InlineExtension(
                $this->freezeAll($node->children ?? []),
                $this->string($node, 'name'),
                attrs: $attrs,
                pos: $pos,
                lang: $lang,
            ),
            default => throw new LogicException('Typed inline closure is not implemented for ' . $node->type),
        };
    }

    private function link(Node $node): Link
    {
        return new Link(
            $this->freezeAll($node->children ?? []),
            href: $this->optString($node, 'href'),
            tooltip: $this->optString($node, 'tooltip'),
            targetKind: $this->optString($node, 'targetKind'),
            key: $this->optString($node, 'key'),
            namespace: $this->optString($node, 'namespace'),
            attrs: $this->attrs($node),
            pos: $this->pos($node),
            lang: $this->optString($node, 'lang'),
            refForm: $this->optString($node, 'refForm'),
        );
    }

    private function image(Node $node): Image
    {
        return new Image(
            src: $this->optString($node, 'src'),
            alt: $this->optString($node, 'alt'),
            decorative: $this->optBool($node, 'decorative'),
            tooltip: $this->optString($node, 'tooltip'),
            targetKind: $this->optString($node, 'targetKind'),
            key: $this->optString($node, 'key'),
            namespace: $this->optString($node, 'namespace'),
            refForm: $this->optString($node, 'refForm'),
            attrs: $this->attrs($node),
            pos: $this->pos($node),
            lang: $this->optString($node, 'lang'),
        );
    }

    private function kind(Node $node): NodeType
    {
        return NodeType::tryFrom($node->type)
            ?? throw new LogicException('Typed inline closure is not implemented for ' . $node->type);
    }

    private function attrs(Node $node): ?Attributes
    {
        $attrs = $node->f['attrs'] ?? null;
        if (!$attrs instanceof Attrs || ($attrs->id === null && $attrs->classes === [] && $attrs->pairs === [])) {
            return null;
        }

        if ($this->repair) {
            return $attrs->finishTyped(span: true);
        }

        return new Attributes(
            id: $attrs->id,
            classes: $attrs->classes === [] ? null : array_values($attrs->classes),
            keyValues: $attrs->pairs === [] ? null : array_values($attrs->pairs),
        );
    }

    private function pos(Node $node): ?Position
    {
        return $node->start < 0 ? null : $this->positions?->typedPosition($node->start, $node->end);
    }

    private function string(Node $node, string $field): string
    {
        $value = $node->f[$field] ?? null;
        if (!is_string($value)) {
            throw new LogicException('Inline ' . $node->type . ' is missing ' . $field);
        }

        return $this->repair ? Utf8::repairIfNeeded($value) : $value;
    }

    private function optString(Node $node, string $field): ?string
    {
        $value = $node->f[$field] ?? null;

        if (!is_string($value)) {
            return null;
        }

        return $this->repair ? Utf8::repairIfNeeded($value) : $value;
    }

    private function optInt(Node $node, string $field): ?int
    {
        $value = $node->f[$field] ?? null;

        return is_int($value) ? $value : null;
    }

    private function optBool(Node $node, string $field): ?bool
    {
        $value = $node->f[$field] ?? null;

        return is_bool($value) ? $value : null;
    }
}
