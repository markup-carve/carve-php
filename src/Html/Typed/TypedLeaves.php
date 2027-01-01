<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\Node\CaptionNumber;
use MarkupCarve\Carve\Ast\Node\CriticComment;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\LiteralInline;
use MarkupCarve\Carve\Ast\Node\Math;
use MarkupCarve\Carve\Ast\Node\RawInline;
use MarkupCarve\Carve\Ast\Node\SmallCaps;
use MarkupCarve\Carve\Ast\Node\Symbol;
use MarkupCarve\Carve\EngineOptions as Options;
use MarkupCarve\Carve\Html\AttrWriter;
use MarkupCarve\Carve\Html\Escape;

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
            $node instanceof Symbol => $this->symbol($node),
            $node instanceof LiteralInline => $this->literal($node),
            $node instanceof SmallCaps => '<span'
                . $this->aw->build(
                    [],
                    null,
                    $this->inline->attrsOf($node->attrs),
                    $node->lang,
                    ['smallcaps'],
                    dir: $node->dir?->value,
                ) . '>'
                . $this->inline->inlines($node->children, true) . '</span>',
            $node instanceof CriticComment => '<span' . $this->aw->build(
                [],
                null,
                AttrWriter::revision('critic_comment', $this->inline->attrsOf($node->attrs)),
                $node->lang,
                ['critic-comment'],
                dir: $node->dir?->value,
            ) . '>' . Escape::text($node->value) . '</span>',
            $node instanceof InlineExtension => $this->extension($node),
            default => null,
        };
    }

    private function symbol(Symbol $node): string
    {
        $glyph = $this->o->symbols[$node->name] ?? Escape::text(':' . $node->name . ':');
        if ($node->attrs === null && $node->lang === null) {
            return $glyph;
        }

        return '<span' . $this->aw->build([], null, $this->inline->attrsOf($node->attrs), $node->lang, dir: $node->dir?->value) . '>'
            . $glyph . '</span>';
    }

    private function literal(LiteralInline $node): string
    {
        if ($node->attrs === null && $node->lang === null && $node->dir === null) {
            return Escape::text($node->value);
        }

        return '<span' . $this->aw->build([], null, $this->inline->attrsOf($node->attrs), $node->lang, dir: $node->dir?->value) . '>'
            . Escape::text($node->value) . '</span>';
    }

    /**
     * C2-H-076: with no extension registered, an inline extension is a span of its name around its content. A
     * qualified one, which writes its fallback, one with slots, and any under a registration take the engine path.
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    private function extension(InlineExtension $node): string
    {
        if (str_contains($node->name, '.')) {
            return ($this->inline->extensionRenderer ?? throw new UnsupportedNode())->inline($node);
        }
        if ($node->slots !== null || $this->o->extensions !== [] && $this->inline->extensionRenderer === null) {
            throw new UnsupportedNode();
        }

        $own = $this->inline->attrsOf($node->attrs);
        $attrs = $this->aw->build([], null, $own, $node->lang, ['ext-' . $node->name], dir: $node->dir?->value);

        return '<span' . $attrs . '>' . $this->inline->inlines($node->children, true) . '</span>';
    }

    /**
     * C2-H-051, C2-H-053: inline raw HTML as it is under `rawHtml`, escaped otherwise; another format is dropped and
     * reported.
     */
    private function rawInline(RawInline $node): string
    {
        if ($node->format !== 'html') {
            $log = $this->inline->log;
            if ($log->tracking) {
                $log->loss('raw-format-dropped', 'warning', ['kind' => 'inline', 'format' => $node->format, 'target' => 'HTML']);
            }

            return '';
        }

        if ($this->o->rawHtml) {
            return $this->o->opaque?->hide($node->value) ?? $node->value;
        }
        $this->inline->log->escapedRaw = true;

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
            dir: $node->dir?->value,
        ) . '>' . ($node->display ? '\\[' : '\\(') . Escape::text($node->value) . ($node->display ? '\\]' : '\\)') . '</span>';
        $number = $this->inline->resolution->equationNumber($node);
        if ($node->display && $number !== null && $node->numberPrefix !== null) {
            $out .= ' <span class="equation-number">' . Escape::text($node->numberPrefix . ' ' . $number) . '</span>';
        }

        return $out;
    }

    /**
     * C2-H-066, C2-H-067: under `roundtrip` a caption number is marked so it reads back as one.
     */
    private function captionNumber(CaptionNumber $node): string
    {
        $number = $this->inline->resolution->captionNumber($node);
        if ($number === null) {
            return '#';
        }

        return $this->o->roundtrip
            ? '<span data-carve-caption-number' . ($this->o->xhtml ? '=""' : '') . '>' . $number . '</span>'
            : (string)$number;
    }
}
