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
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Ast\Value\Position;
use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Block\TypedPositions;
use MarkupCarve\Carve\Diagnostics\TypedFindings;
use MarkupCarve\Carve\Node;

/**
 * Closes the inline builders of one content into generated readonly nodes once pairing has finished.
 *
 * The scanner and finisher still pair on mutable builders; nothing outside the content being closed is copied.
 *
 * The fields the scanner and finisher set on each builder kind; a missing required field is a parser bug.
 *
 * @phpstan-type TextFields array{value: string, lang?: string, attrs?: \MarkupCarve\Carve\Attrs}
 * @phpstan-type LeafFields array{value: string, lang?: string, format: string, display: bool, number?: int,
 *     numberPrefix?: string, form: string}
 * @phpstan-type LinkFields array{href?: string, src?: string, alt?: string, decorative?: bool, tooltip?: string,
 *     targetKind?: string, key?: string, namespace?: string, lang?: string, refForm?: string}
 * @phpstan-type ReferenceFields array{key: string, namespace: string, href?: string, display?: string, number?: int,
 *     name: string, lang?: string}
 * @phpstan-type NamedFields array{key: string, namespace: string, expansion?: string, href: string, text?: string,
 *     target: string, kind: string, label?: string, source: string, glyph: string, name: string, mode: string, n?: int,
 *     lang?: string}
 *
 * @internal
 */
final class TypedInlineFreezer
{
    public function __construct(
        private ?TypedPositions $positions,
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
            // Plain text, most of any content, closes here without a call.
            if ($node->type === 'text' && !isset($node->f['attrs'])) {
                /** @var TextFields $f */
                $f = $node->f;
                $out[] = new Text(
                    $f['value'],
                    null,
                    null,
                    $node->start < 0 ? null : $this->positions?->typedPosition($node->start, $node->end),
                    null,
                    null,
                    null,
                    $f['lang'] ?? null,
                );

                continue;
            }
            $out[] = $this->freeze($node);
        }

        return $out;
    }

    /**
     * Builders are read field by field without helpers: this runs once per inline node of the document.
     */
    public function freeze(Node $node): InlineContent
    {
        /** @var TextFields $f */
        $f = $node->f;
        $pos = $node->start < 0 ? null : $this->positions?->typedPosition($node->start, $node->end);
        if ($node->type === 'text' && !isset($f['attrs'])) {
            // Positional: named arguments that skip defaults take a slower call path, once per text node.
            return new Text($f['value'], null, null, $pos, null, null, null, $f['lang'] ?? null);
        }
        $attrs = isset($f['attrs']) ? $this->attrs($f['attrs']) : null;
        $closed = $this->closed($node, $attrs, $pos);
        if ($attrs?->id !== null && $closed instanceof AstNode) {
            $this->findings?->authoredNode($closed, $f['attrs'], $node->start, $node->end);
        }

        return $closed;
    }

    private function closed(Node $node, ?Attributes $attrs, ?Position $pos): InlineContent
    {
        return match ($node->type) {
            'text' => $this->text($node, $attrs, $pos),
            'soft_break' => new SoftBreak(null, null, $pos),
            'hard_break' => new HardBreak(attrs: $attrs, pos: $pos),
            'non_breaking_space' => new NonBreakingSpace(attrs: $attrs, pos: $pos),
            'emphasis', 'strong', 'underline', 'strike', 'highlight', 'superscript', 'subscript', 'insert', 'delete',
            'span', 'small_caps' => $this->wrapper($node, $attrs, $pos),
            'code', 'literal_inline', 'critic_comment', 'raw_inline', 'math', 'comment' => $this->leaf($node, $attrs, $pos),
            'link' => $this->link($node, $attrs, $pos),
            'image' => $this->image($node, $attrs, $pos),
            default => $this->reference($node, $attrs, $pos),
        };
    }

    private function text(Node $node, ?Attributes $attrs, ?Position $pos): Text
    {
        /** @var TextFields $f */
        $f = $node->f;

        return new Text($f['value'], attrs: $attrs, pos: $pos, lang: $f['lang'] ?? null);
    }

    private function wrapper(Node $node, ?Attributes $attrs, ?Position $pos): InlineContent
    {
        $children = $this->freezeAll($node->children ?? []);
        /** @var TextFields $f */
        $f = $node->f;
        $lang = $f['lang'] ?? null;

        return match ($node->type) {
            'emphasis' => new Emphasis($children, $attrs, null, $pos, null, null, null, $lang),
            'strong' => new Strong($children, $attrs, null, $pos, null, null, null, $lang),
            'underline' => new Underline($children, $attrs, null, $pos, null, null, null, $lang),
            'strike' => new Strike($children, $attrs, null, $pos, null, null, null, $lang),
            'highlight' => new Highlight($children, $attrs, null, $pos, null, null, null, $lang),
            'superscript' => new Superscript($children, $attrs, null, $pos, null, null, null, $lang),
            'subscript' => new Subscript($children, $attrs, null, $pos, null, null, null, $lang),
            'insert' => new Insert($children, $attrs, null, $pos, null, null, null, $lang),
            'delete' => new Delete($children, $attrs, null, $pos, null, null, null, $lang),
            'small_caps' => new SmallCaps($children, $attrs, null, $pos, null, null, null, $lang),
            default => new Span($children, $attrs, null, $pos, null, null, null, $lang),
        };
    }

    private function leaf(Node $node, ?Attributes $attrs, ?Position $pos): InlineContent
    {
        /** @var LeafFields $f */
        $f = $node->f;
        $lang = $f['lang'] ?? null;

        return match ($node->type) {
            'code' => new Code($f['value'], attrs: $attrs, pos: $pos, lang: $lang),
            'literal_inline' => new LiteralInline($f['value'], attrs: $attrs, pos: $pos, lang: $lang),
            'critic_comment' => new CriticComment($f['value'], attrs: $attrs, pos: $pos, lang: $lang),
            'raw_inline' => new RawInline($f['format'], $f['value'], attrs: $attrs, pos: $pos, lang: $lang),
            'math' => new Math(
                $f['display'] === true,
                $f['value'],
                number: $f['number'] ?? null,
                numberPrefix: $f['numberPrefix'] ?? null,
                attrs: $attrs,
                pos: $pos,
                lang: $lang,
            ),
            default => new Comment($f['form'], $f['value'], pos: $pos),
        };
    }

    private function reference(Node $node, ?Attributes $attrs, ?Position $pos): InlineContent
    {
        /** @var ReferenceFields $f */
        $f = $node->f;
        $lang = $f['lang'] ?? null;

        return match ($node->type) {
            'xref' => new Xref(
                $f['key'],
                $f['namespace'],
                href: $f['href'] ?? null,
                display: $f['display'] ?? null,
                attrs: $attrs,
                pos: $pos,
                lang: $lang,
            ),
            'symbol' => new Symbol($f['name'], attrs: $attrs, pos: $pos, lang: $lang),
            'tag' => new Tag($f['name'], attrs: $attrs, pos: $pos, lang: $lang),
            'footnote_ref' => new FootnoteRef($f['key'], $f['namespace'], $f['number'] ?? null, $attrs, pos: $pos, lang: $lang),
            'inline_footnote' => new InlineFootnote(
                $this->freezeAll($node->children ?? []),
                number: $f['number'] ?? null,
                attrs: $attrs,
                pos: $pos,
                lang: $lang,
            ),
            default => $this->named($node, $attrs, $pos),
        };
    }

    private function link(Node $node, ?Attributes $attrs, ?Position $pos): Link
    {
        /** @var LinkFields $f */
        $f = $node->f;
        $lang = $f['lang'] ?? null;

        return new Link(
            $this->freezeAll($node->children ?? []),
            href: $f['href'] ?? null,
            tooltip: $f['tooltip'] ?? null,
            targetKind: $f['targetKind'] ?? null,
            key: $f['key'] ?? null,
            namespace: $f['namespace'] ?? null,
            attrs: $attrs,
            pos: $pos,
            lang: $lang,
            refForm: $f['refForm'] ?? null,
        );
    }

    private function image(Node $node, ?Attributes $attrs, ?Position $pos): Image
    {
        /** @var LinkFields $f */
        $f = $node->f;
        $lang = $f['lang'] ?? null;

        return new Image(
            src: $f['src'] ?? null,
            alt: $f['alt'] ?? null,
            decorative: $f['decorative'] ?? null,
            tooltip: $f['tooltip'] ?? null,
            targetKind: $f['targetKind'] ?? null,
            key: $f['key'] ?? null,
            namespace: $f['namespace'] ?? null,
            refForm: $f['refForm'] ?? null,
            attrs: $attrs,
            pos: $pos,
            lang: $lang,
        );
    }

    private function named(Node $node, ?Attributes $attrs, ?Position $pos): InlineContent
    {
        /** @var NamedFields $f */
        $f = $node->f;
        $lang = $f['lang'] ?? null;

        return match ($node->type) {
            'abbreviation' => new Abbreviation(
                $f['key'],
                $f['namespace'],
                expansion: $f['expansion'] ?? null,
                attrs: $attrs,
                pos: $pos,
                lang: $lang,
            ),
            'autolink' => new Autolink($f['href'], text: $f['text'] ?? null, attrs: $attrs, pos: $pos, lang: $lang),
            'mention' => new Mention($f['target'], $f['kind'], label: $f['label'] ?? null, attrs: $attrs, pos: $pos, lang: $lang),
            'smart_punctuation' => new SmartPunctuation(
                $f['kind'],
                $f['source'],
                $f['glyph'],
                attrs: $attrs,
                pos: $pos,
                lang: $lang,
            ),
            'snippet_use' => new SnippetUse($f['name'], $f['mode'], pos: $pos),
            'caption_number' => new CaptionNumber($f['n'] ?? null, attrs: $attrs, pos: $pos, lang: $lang),
            'inline_extension' => new InlineExtension(
                $this->freezeAll($node->children ?? []),
                $f['name'],
                attrs: $attrs,
                pos: $pos,
                lang: $lang,
            ),
            default => throw new LogicException('Typed inline closure is not implemented for ' . $node->type),
        };
    }

    private function attrs(Attrs $attrs): ?Attributes
    {
        if ($attrs->id === null && $attrs->classes === [] && $attrs->pairs === []) {
            return null;
        }

        return new Attributes(
            id: $attrs->id,
            classes: $attrs->classes === [] ? null : array_values($attrs->classes),
            keyValues: $attrs->pairs === [] ? null : array_values($attrs->pairs),
        );
    }
}
