<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Export\Typed;

use MarkupCarve\Carve\Ast\Generated\Autolink;
use MarkupCarve\Carve\Ast\Generated\CaptionNumber;
use MarkupCarve\Carve\Ast\Generated\Code;
use MarkupCarve\Carve\Ast\Generated\Comment;
use MarkupCarve\Carve\Ast\Generated\Delete;
use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Generated\Emphasis;
use MarkupCarve\Carve\Ast\Generated\FootnoteRef;
use MarkupCarve\Carve\Ast\Generated\HardBreak;
use MarkupCarve\Carve\Ast\Generated\Highlight;
use MarkupCarve\Carve\Ast\Generated\Image;
use MarkupCarve\Carve\Ast\Generated\InlineFootnote;
use MarkupCarve\Carve\Ast\Generated\Insert;
use MarkupCarve\Carve\Ast\Generated\Link;
use MarkupCarve\Carve\Ast\Generated\LiteralInline;
use MarkupCarve\Carve\Ast\Generated\Math;
use MarkupCarve\Carve\Ast\Generated\Mention;
use MarkupCarve\Carve\Ast\Generated\NonBreakingSpace;
use MarkupCarve\Carve\Ast\Generated\SmallCaps;
use MarkupCarve\Carve\Ast\Generated\SmartPunctuation;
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
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Export\Exporter;
use MarkupCarve\Carve\Export\Text as Sgr;
use MarkupCarve\Carve\Html\InlineRenderer;
use MarkupCarve\Carve\Html\Typed\TypedPlainText;
use MarkupCarve\Carve\Html\Typed\TypedXrefs;
use MarkupCarve\Carve\Html\Typed\UnsupportedNode;
use MarkupCarve\Carve\Html\UrlPolicy;
use MarkupCarve\Carve\Options;

/**
 * Inline readonly nodes as plain text or ANSI, the output of Text's inline writers for the kinds it covers. A node
 * that would record a loss throws UnsupportedNode, so the export takes the engine path, which records it.
 *
 * @internal
 */
final class TypedTextInlines
{
    /**
     * Exporter::nested(): blocks and inline lists nest this deep at most.
     */
    public int $depth = 0;

    public int $linkDepth = 0;

    private int $level = 0;

    private int $derivedLeft = Exporter::DERIVED_TEXT_BYTES;

    private ?TypedXrefs $xrefs = null;

    private ?TypedPlainText $glyphs = null;

    /**
     * @param \MarkupCarve\Carve\Options $o
     * @param bool $ansi
     * @param \MarkupCarve\Carve\Ast\Generated\Document $document
     * @param array<string, true> $footnotes The keys of the footnote definitions.
     */
    public function __construct(private Options $o, public readonly bool $ansi, private Document $document, private array $footnotes)
    {
    }

    public function style(string $text, string $codes): string
    {
        return $this->ansi ? $codes . $text . Sgr::RESET : $text;
    }

    /**
     * Text::clean(): the control characters the target cannot show are dropped.
     */
    public function clean(string $text): string
    {
        if (!$this->ansi && strpbrk($text, "\r\x7f\xc2") === false) {
            return $text;
        }

        return $this->ansi
            ? (string)preg_replace('/[\x00-\x08\x0b-\x1f\x{7f}-\x{9f}]/u', '', $text)
            : (string)preg_replace('/[\r\x{7f}-\x{9f}]/u', '', $text);
    }

    /**
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    public function enter(): void
    {
        if ($this->depth >= Exporter::MAX_DEPTH) {
            throw new UnsupportedNode();
        }
        $this->depth++;
    }

    /**
     * @param array<\MarkupCarve\Carve\Ast\InlineContent> $list
     */
    public function inlines(array $list): string
    {
        $this->enter();
        $inside = $this->level > 0;
        $this->level++;
        $out = '';
        foreach ($list as $at => $node) {
            if (($node instanceof SoftBreak || $node instanceof HardBreak) && self::skippedBreak($list, $at, $inside)) {
                continue;
            }
            $out .= $this->inline($node);
        }
        $this->level--;
        $this->depth--;

        return $out;
    }

    /**
     * Exporter::isSkippedBreak(): the break beside a line of only comments.
     *
     * @param array<\MarkupCarve\Carve\Ast\InlineContent> $nodes
     * @param int $at
     * @param bool $nested
     */
    public static function skippedBreak(array $nodes, int $at, bool $nested): bool
    {
        return self::commentLine($nodes, $at - 1, -1, false, $nested) || self::commentLine($nodes, $at + 1, 1, true, $nested);
    }

    /**
     * @param array<\MarkupCarve\Carve\Ast\InlineContent> $nodes
     * @param int $from
     * @param int $step
     * @param bool $atEnd
     * @param bool $nested
     */
    private static function commentLine(array $nodes, int $from, int $step, bool $atEnd, bool $nested): bool
    {
        $comment = false;
        $count = count($nodes);
        for ($at = $from; $at >= 0 && $at < $count; $at += $step) {
            $node = $nodes[$at];
            if ($node instanceof Comment) {
                $comment = true;
            } elseif ($node instanceof SoftBreak || $node instanceof HardBreak) {
                return $comment && !$atEnd;
            } elseif (!$node instanceof Text || preg_match('/^[ \t]*$/', $node->value) !== 1) {
                return false;
            }
        }

        return $comment && !$nested;
    }

    private function inline(InlineContent $node): string
    {
        return match (true) {
            $node instanceof Text => $this->clean($node->value),
            $node instanceof SoftBreak => ' ',
            $node instanceof HardBreak => "\n",
            $node instanceof Emphasis => $this->style($this->inlines($node->children), Sgr::ITALIC),
            $node instanceof Strong => $this->strong($node),
            $node instanceof Code => $this->style($this->clean($node->value), Sgr::FG_BRIGHT_YELLOW),
            $node instanceof Link => $this->link($node),
            $node instanceof SmartPunctuation => $this->smart($node),
            $node instanceof FootnoteRef, $node instanceof InlineFootnote => $this->noteRef($node),
            $node instanceof Comment => '',
            default => $this->decorated($node),
        };
    }

    private function decorated(InlineContent $node): string
    {
        return match (true) {
            $node instanceof Underline => $this->style($this->inlines($node->children), Sgr::UNDERLINE),
            $node instanceof Strike => $this->style($this->inlines($node->children), Sgr::STRIKE),
            $node instanceof Highlight => $this->style($this->inlines($node->children), Sgr::REVERSE . Sgr::FG_YELLOW),
            $node instanceof Insert => $this->style($this->inlines($node->children), Sgr::FG_GREEN . Sgr::UNDERLINE),
            $node instanceof Delete => $this->ansi
                ? $this->style($this->inlines($node->children), Sgr::STRIKE . Sgr::FG_RED) : '~' . $this->inlines($node->children) . '~',
            $node instanceof Subscript => $this->ansi
                ? Sgr::mapOutsideSgr($this->inlines($node->children), Sgr::SUBSCRIPT) : $this->inlines($node->children),
            $node instanceof Superscript => $this->ansi
                ? Sgr::mapOutsideSgr($this->inlines($node->children), Sgr::SUPERSCRIPT) : $this->inlines($node->children),
            $node instanceof SmallCaps => $this->inlines($node->children),
            $node instanceof Span => $this->span($node),
            default => $this->leaf($node),
        };
    }

    /**
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    private function leaf(InlineContent $node): string
    {
        return match (true) {
            $node instanceof Image => $this->image($node),
            $node instanceof Autolink => $this->autolink($node),
            $node instanceof Xref => $this->xref($node),
            $node instanceof LiteralInline => $this->clean($node->value),
            $node instanceof Math => $this->math($node),
            $node instanceof Symbol => ':' . $this->clean($node->name) . ':',
            $node instanceof Mention => $this->clean($node->label ?? '@' . $node->target),
            $node instanceof Tag => '#' . $this->clean($node->name),
            $node instanceof CaptionNumber => $node->n === null ? '#' : (string)$node->n,
            $node instanceof NonBreakingSpace => Sgr::NBSP_HOLD,
            // Ruby, raw inlines and editorial comments record a loss; extensions and abbreviations have their own writers.
            default => throw new UnsupportedNode(),
        };
    }

    private function strong(Strong $node): string
    {
        $only = count($node->children) === 1 ? $node->children[0] : null;
        if ($this->ansi && $only instanceof Emphasis) {
            return $this->style($this->inlines($only->children), Sgr::BOLD . Sgr::ITALIC);
        }

        return $this->style($this->inlines($node->children), Sgr::BOLD);
    }

    /**
     * Exporter::smartText(): the source while smart typography is off, else the glyph of the quotes.
     */
    private function smart(SmartPunctuation $node): string
    {
        if (!$this->o->smartTypography) {
            return $node->source;
        }
        $quotes = $this->o->textQuotes();
        if ($quotes === null) {
            return $node->glyph;
        }

        $this->glyphs ??= new TypedPlainText(false, $quotes);

        return $this->glyphs->of([$node]);
    }

    private function link(Link $node): string
    {
        if ($node->key !== null && $node->href === null) {
            $label = $this->referenceLabel($node->refForm, $node->key, $node->attrs, $node->lang);

            return '[' . $this->inlines($node->children) . ']' . $this->clean($label);
        }
        if ($this->linkDepth > 0) {
            return $this->inlines($node->children);
        }
        $this->linkDepth++;
        $label = $this->inlines($node->children);
        $this->linkDepth--;
        if (!$this->ansi) {
            return $label;
        }
        $authored = Exporter::stripBidi($this->clean($node->href ?? ''));
        $out = $this->style($label, Sgr::UNDERLINE . Sgr::FG_BLUE);
        if ($authored !== '' && !str_starts_with($authored, '#') && $authored !== Sgr::stripAnsi($label)) {
            $out .= $this->style(' (' . $this->destination($authored) . ')', Sgr::DIM);
        }

        return $out;
    }

    /**
     * Exporter::allowedDestination(): a denied destination records a loss.
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    public function destination(string $url): string
    {
        return UrlPolicy::passes($url, $this->o) ? $url : throw new UnsupportedNode();
    }

    /**
     * Exporter::referenceLabel(): the label of an unresolved reference with its attributes as text.
     */
    private function referenceLabel(?string $refForm, string $key, ?Attributes $attributes, ?string $lang): string
    {
        $label = match ($refForm) {
            'collapsed' => '[]',
            'shortcut' => '',
            default => '[' . $key . ']',
        };

        return $label . InlineRenderer::attributeText($this->attrs($attributes), $lang);
    }

    private function image(Image $node): string
    {
        $alt = $this->clean($node->alt ?? '');
        if ($node->key !== null && $node->src === null) {
            return '![' . $alt . ']' . $this->clean($this->referenceLabel($node->refForm, $node->key, $node->attrs, $node->lang));
        }
        if (!$this->ansi) {
            return $alt;
        }

        return $this->style('[img:', Sgr::FG_MAGENTA) . ($alt === '' ? '' : ' ' . $alt) . $this->style(']', Sgr::FG_MAGENTA);
    }

    private function noteRef(FootnoteRef|InlineFootnote $node): string
    {
        if ($node instanceof InlineFootnote) {
            $depth = $this->linkDepth;
            $this->linkDepth = 0;
            $out = '(' . $this->inlines($node->children) . ')';
            $this->linkDepth = $depth;

            return $out;
        }
        $key = $this->clean($node->key);
        if ($node->number === null && !isset($this->footnotes[$node->key])) {
            $attrs = $node->attrs;
            if (
                $attrs !== null && $attrs->id === null && count($attrs->classes ?? []) === 1 && $attrs->keyValues === null
                && $node->lang === null
            ) {
                return '[^' . $key . ']{.' . $this->clean(($attrs->classes ?? [])[0]) . '}';
            }

            return '[^' . $key . ']' . $this->clean(InlineRenderer::attributeText($this->attrs($attrs), $node->lang));
        }

        return $this->style('[' . $key . ']', Sgr::FG_CYAN . Sgr::BOLD);
    }

    private function math(Math $node): string
    {
        $number = $node->display && $node->number !== null
            ? ' ' . $this->clean($node->numberPrefix ?? '') . ' ' . $node->number : '';

        return $this->style($this->clean($node->value), Sgr::FG_BRIGHT_MAGENTA) . $number;
    }

    private function autolink(Autolink $node): string
    {
        $text = $this->clean($node->text ?? $node->href);

        return $this->linkDepth > 0 ? $text : $this->style($text, Sgr::UNDERLINE . Sgr::FG_BLUE);
    }

    /**
     * Exporter::xrefText(): the target's text, drawn from the derived-text budget, or the reference as typed.
     */
    private function xref(Xref $node): string
    {
        $text = null;
        if ($node->href !== null) {
            $written = new TypedPlainText(!$this->o->smartTypography, $this->o->textQuotes());
            $this->xrefs ??= new TypedXrefs($this->document, $this->o, $written);
            $text = $this->xrefs->plain($node->key);
        }
        if ($text === null) {
            return $this->clean('</#' . $node->key . '>');
        }
        $this->derive($text);
        $text = $this->clean($text);

        return $this->linkDepth === 0 ? $this->style($text, Sgr::UNDERLINE . Sgr::FG_BLUE) : $text;
    }

    /**
     * Text::span(): a span with an `abbr` value writes it after its content.
     */
    private function span(Span $node): string
    {
        $abbr = $this->attrs($node->attrs)?->exact('abbr');
        if ($abbr === null) {
            return $this->inlines($node->children);
        }
        $inner = $this->inlines($node->children);
        if ($abbr === '') {
            return $inner;
        }
        $this->derive($abbr);

        return $inner . $this->style(' (' . $this->clean($abbr) . ')', Sgr::DIM);
    }

    /**
     * Exporter::drawDerived(): running over the budget records a loss.
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    private function derive(string $text): void
    {
        if (strlen($text) > $this->derivedLeft) {
            throw new UnsupportedNode();
        }
        $this->derivedLeft -= strlen($text);
    }

    /**
     * The engine form of authored attributes, which InlineRenderer::attributeText() writes.
     */
    private function attrs(?Attributes $attributes): ?Attrs
    {
        if ($attributes === null) {
            return null;
        }
        $attrs = new Attrs();
        $attrs->id = $attributes->id;
        $attrs->classes = $attributes->classes ?? [];
        foreach ($attributes->keyValues ?? [] as [$key, $value]) {
            $attrs->pairs[] = [$key, $value];
        }

        return $attrs;
    }
}
