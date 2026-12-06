<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use MarkupCarve\Carve\Ast\Generated\CaptionNumber;
use MarkupCarve\Carve\Ast\Generated\CriticComment;
use MarkupCarve\Carve\Ast\Generated\LiteralInline;
use MarkupCarve\Carve\Ast\Generated\Math;
use MarkupCarve\Carve\Ast\Generated\RawInline;
use MarkupCarve\Carve\Ast\Generated\SmallCaps;
use MarkupCarve\Carve\Ast\Generated\Symbol;
use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Html\AttrWriter;
use MarkupCarve\Carve\Html\Escape;
use MarkupCarve\Carve\Options;

/**
 * The text-like inline kinds: raw and literal text, symbols, small caps, editorial comments, math and caption numbers
 * (C2-H-051, C2-H-066, C2-H-072, C2-H-101).
 *
 * @internal
 */
final class TypedLeaves
{
    public function __construct(private Options $o, private AttrWriter $aw, private TypedInlineRenderer $inline)
    {
    }

    /**
     * Raw and literal text, mentions, tags, symbols and the other text-like kinds; null for a kind it does not write.
     */
    public function of(InlineContent $node): ?string
    {
        return match (true) {
            $node instanceof RawInline => $this->rawInline($node),
            $node instanceof CaptionNumber => $this->captionNumber($node),
            $node instanceof Symbol => $node->attrs === null && $node->lang === null
                ? $this->o->symbols[$node->name] ?? Escape::text(':' . $node->name . ':')
                : '<span' . $this->aw->build([], null, $this->inline->attrsOf($node->attrs), $node->lang, dir: $node->dir) . '>'
                    . ($this->o->symbols[$node->name] ?? Escape::text(':' . $node->name . ':')) . '</span>',
            $node instanceof LiteralInline => $node->attrs === null && $node->lang === null && $node->dir === null
                ? Escape::text($node->value)
                : '<span' . $this->aw->build([], null, $this->inline->attrsOf($node->attrs), $node->lang, dir: $node->dir) . '>'
                    . Escape::text($node->value) . '</span>',
            $node instanceof SmallCaps => '<span'
                . $this->aw->build([], null, $this->inline->attrsOf($node->attrs), $node->lang, ['smallcaps'], dir: $node->dir) . '>'
                . $this->inline->inlines($node->children, true) . '</span>',
            $node instanceof CriticComment => '<span' . $this->aw->build(
                [],
                null,
                AttrWriter::revision('critic_comment', $this->inline->attrsOf($node->attrs)),
                $node->lang,
                ['critic-comment'],
                dir: $node->dir,
            ) . '>' . Escape::text($node->value) . '</span>',
            default => null,
        };
    }

    /**
     * C2-H-051, C2-H-053: inline raw HTML as it is under `rawHtml`, escaped otherwise; another format is reported by
     * the engine path.
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    private function rawInline(RawInline $node): string
    {
        if ($node->format !== 'html') {
            throw new UnsupportedNode();
        }

        if ($this->o->rawHtml) {
            return $node->value;
        }

        return $this->o->roundtrip
            ? '<span data-carve-raw="' . Escape::attr($node->format) . '">' . Escape::text($node->value) . '</span>'
            : Escape::text($node->value);
    }

    /**
     * C2-H-072, C2-H-151: inline or display math, with the number of a numbered equation.
     */
    public function math(Math $node): string
    {
        $out = '<span' . $this->aw->build(
            [],
            null,
            $this->inline->attrsOf($node->attrs),
            $node->lang,
            ['math', $node->display ? 'display' : 'inline'],
            [],
            [['role', 'math']],
            dir: $node->dir,
        ) . '>' . ($node->display ? '\\[' : '\\(') . Escape::text($node->value) . ($node->display ? '\\]' : '\\)') . '</span>';
        if ($node->display && $node->number !== null && $node->numberPrefix !== null) {
            $out .= ' <span class="equation-number">' . Escape::text($node->numberPrefix . ' ' . $node->number) . '</span>';
        }

        return $out;
    }

    /**
     * C2-H-066, C2-H-067: under `roundtrip` a caption number is marked so it reads back as one.
     */
    private function captionNumber(CaptionNumber $node): string
    {
        if ($node->n === null) {
            return '#';
        }

        return $this->o->roundtrip
            ? '<span data-carve-caption-number' . ($this->o->xhtml ? '=""' : '') . '>' . $node->n . '</span>'
            : (string)$node->n;
    }
}
