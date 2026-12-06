<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use MarkupCarve\Carve\Ast\Generated\Abbreviation;
use MarkupCarve\Carve\Ast\Generated\Autolink;
use MarkupCarve\Carve\Ast\Generated\CaptionNumber;
use MarkupCarve\Carve\Ast\Generated\Code;
use MarkupCarve\Carve\Ast\Generated\Comment;
use MarkupCarve\Carve\Ast\Generated\CriticComment;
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
use MarkupCarve\Carve\Ast\Generated\LinkReferenceDefinition;
use MarkupCarve\Carve\Ast\Generated\LiteralInline;
use MarkupCarve\Carve\Ast\Generated\Math;
use MarkupCarve\Carve\Ast\Generated\Mention;
use MarkupCarve\Carve\Ast\Generated\NonBreakingSpace;
use MarkupCarve\Carve\Ast\Generated\RawInline;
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
use MarkupCarve\Carve\Html\AttrWriter;
use MarkupCarve\Carve\Html\Escape;
use MarkupCarve\Carve\Html\InlineRenderer;
use MarkupCarve\Carve\Html\Social;
use MarkupCarve\Carve\Html\UrlPolicy;
use MarkupCarve\Carve\Html\VerseText;
use MarkupCarve\Carve\Options;

/**
 * Inline readonly nodes to HTML, the output of InlineRenderer for the node kinds it covers (C2-H-072 to C2-H-101).
 *
 * @internal
 */
final class TypedInlineRenderer
{
    /**
     * The element of each delimiter span (Tables::DELIMITER_HTML by node class).
     *
     * @var array<class-string<\MarkupCarve\Carve\Ast\InlineContent>, string>
     */
    private const DELIMITERS = [
        Delete::class => 'del',
        Emphasis::class => 'em',
        Highlight::class => 'mark',
        Insert::class => 'ins',
        Strike::class => 's',
        Strong::class => 'strong',
        Subscript::class => 'sub',
        Superscript::class => 'sup',
        Underline::class => 'u',
    ];

    private int $linkDepth = 0;

    /**
     * Note marks inside a link, written after its `</a>`.
     */
    private string $moved = '';

    /**
     * The document being written, for the notes its first mark asks for.
     */
    public ?Document $document = null;

    public ?TypedNotes $notes = null;

    /**
     * The first link definition of each key among the document's blocks (C2-B-085).
     *
     * @var array<string, \MarkupCarve\Carve\Ast\Generated\LinkReferenceDefinition>
     */
    public array $linkDefs = [];

    private ?VerseText $verseText = null;

    /**
     * Set while a line of a line block is written.
     */
    private bool $verse = false;

    private bool $verseLead = false;

    public TypedSpans $spans;

    /**
     * Generated text: smart punctuation as its source while smart typography is off (PlainText::written()).
     */
    public readonly TypedPlainText $plain;

    /**
     * The images with long descriptions met so far, in document order; a paragraph among blocks writes those it
     * added after itself (C2-H-080).
     *
     * @var array<\MarkupCarve\Carve\Ast\Generated\Image>
     */
    public array $longImages = [];

    private ?TypedXrefs $xrefs = null;

    private string $softBreak;

    private string $hardBreak;

    public function __construct(private Options $o, private AttrWriter $aw)
    {
        $this->spans = new TypedSpans($o, $aw, $this);
        $this->plain = new TypedPlainText(!$o->smartTypography, $o->smartTypography ? $o->quotes : null);
        $this->hardBreak = $o->xhtml ? "<br />\n" : "<br>\n";
        $this->softBreak = match ($o->softBreak) {
            'br' => $this->hardBreak,
            'space' => ' ',
            default => "\n",
        };
    }

    /**
     * The HTML of an inline list. A comment writes nothing; a list of several nodes with one is written again without
     * the line breaks C2-H-069 drops.
     *
     * @param array<\MarkupCarve\Carve\Ast\InlineContent> $nodes
     * @param bool $nested The list is the content of an inline element, not of a block.
     */
    public function inlines(array $nodes, bool $nested = false): string
    {
        if ($this->verse) {
            return $this->verseInlines($nodes, $nested);
        }
        $out = '';
        try {
            foreach ($nodes as $node) {
                if ($node instanceof Text) {
                    $value = $node->value;
                    $out .= strcspn($value, Escape::TEXT_SPECIAL) === strlen($value) ? $value : Escape::text($value);
                } elseif ($node instanceof SoftBreak) {
                    $out .= $this->softBreak;
                } else {
                    $out .= $this->other($node);
                }
            }
        } catch (CommentInList) {
            return count($nodes) > 1 ? $this->withoutCommentLines($nodes, $nested) : '';
        }

        return $out;
    }

    /**
     * C2-H-043: one line of a line block, its whitespace kept. Text inside an element is never the lead of its line.
     * A comment takes the engine path, which drops the breaks beside it.
     *
     * @param array<\MarkupCarve\Carve\Ast\InlineContent> $nodes
     */
    public function verseLine(array $nodes): string
    {
        $this->verseText ??= new VerseText();
        $this->verse = true;
        $this->verseLead = true;
        try {
            return $this->verseInlines($nodes, false);
        } finally {
            $this->verse = false;
            $this->verseLead = false;
        }
    }

    /**
     * InlineRenderer::inlines() in verse: text keeps its whitespace, the lead of the line until something is written.
     *
     * @param array<\MarkupCarve\Carve\Ast\InlineContent> $nodes
     * @param bool $nested
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    private function verseInlines(array $nodes, bool $nested): string
    {
        $verseText = $this->verseText ?? throw new UnsupportedNode();
        $restore = $nested && $this->verseLead;
        if ($restore) {
            $this->verseLead = false;
        }
        $out = '';
        foreach ($nodes as $node) {
            $written = strlen($out);
            $out .= match (true) {
                $node instanceof Text => $verseText->write($node->value, $this->verseLead),
                $node instanceof SoftBreak => $this->softBreak,
                $node instanceof Comment => throw new UnsupportedNode(),
                default => $this->other($node),
            };
            // A node that writes nothing leaves the lead of the line in place.
            if ($this->verseLead && strlen($out) > $written) {
                $this->verseLead = false;
            }
        }
        if ($restore) {
            $this->verseLead = true;
        }

        return $out;
    }

    /**
     * @param array<\MarkupCarve\Carve\Ast\InlineContent> $nodes
     * @param bool $nested
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    private function withoutCommentLines(array $nodes, bool $nested): string
    {
        if ($this->moved !== '') {
            // A note mark the first pass moved behind the link would move twice.
            throw new UnsupportedNode();
        }
        $out = '';
        foreach ($this->dropCommentLineBreaks($nodes, $nested) as $node) {
            if ($node instanceof Text) {
                $out .= Escape::text($node->value);
            } elseif ($node instanceof SoftBreak) {
                $out .= $this->softBreak;
            } elseif (!$node instanceof Comment) {
                $out .= $this->other($node);
            }
        }

        return $out;
    }

    /**
     * C2-H-069: one line break beside each line that holds only comments is not written, judged in this list alone.
     *
     * @param array<\MarkupCarve\Carve\Ast\InlineContent> $nodes
     * @param bool $nested
     *
     * @return array<\MarkupCarve\Carve\Ast\InlineContent>
     */
    public function dropCommentLineBreaks(array $nodes, bool $nested): array
    {
        $drop = [];
        $count = count($nodes);
        $lineStart = 0;
        for ($i = 0; $i <= $count; $i++) {
            if ($i < $count && !$nodes[$i] instanceof SoftBreak && !$nodes[$i] instanceof HardBreak) {
                continue;
            }
            if ($this->commentOnly($nodes, $lineStart, $i)) {
                if ($i < $count && ($lineStart > 0 || !$nested)) {
                    $drop[$i] = true;
                } elseif ($i === $count && $lineStart > 0 && !$nested) {
                    $drop[$lineStart - 1] = true;
                }
            }
            $lineStart = $i + 1;
        }

        return $drop === [] ? $nodes : array_values(array_diff_key($nodes, $drop));
    }

    /**
     * @param array<\MarkupCarve\Carve\Ast\InlineContent> $nodes
     * @param int $from
     * @param int $to
     *
     * @return bool
     */
    private function commentOnly(array $nodes, int $from, int $to): bool
    {
        $comment = false;
        for ($i = $from; $i < $to; $i++) {
            $node = $nodes[$i];
            if ($node instanceof Comment) {
                $comment = true;
            } elseif (!$node instanceof Text || trim($node->value, " \t") !== '') {
                return false;
            }
        }

        return $comment;
    }

    private function other(InlineContent $node): string
    {
        if (
            $node instanceof Emphasis || $node instanceof Strong || $node instanceof Delete || $node instanceof Insert
            || $node instanceof Highlight || $node instanceof Strike || $node instanceof Subscript
            || $node instanceof Superscript || $node instanceof Underline
        ) {
            $tag = self::DELIMITERS[$node::class];
            $attrs = $node->attrs === null && $node->lang === null && $node->dir === null ? '' : $this->aw->build(
                [],
                null,
                AttrWriter::revision($node->type()->value, $this->attrsOf($node->attrs)),
                $node->lang,
                dir: $node->dir,
            );

            return '<' . $tag . $attrs . '>' . $this->inlines($node->children, true) . '</' . $tag . '>';
        }
        if ($node instanceof Code) {
            $attrs = $node->attrs === null && $node->lang === null && $node->dir === null
                ? '' : $this->aw->build([], null, $this->attrsOf($node->attrs), $node->lang, dir: $node->dir);

            return '<code' . $attrs . '>' . Escape::text($node->value) . '</code>';
        }
        if ($node instanceof Link) {
            return $this->link($node);
        }
        if ($node instanceof HardBreak) {
            return $this->hardBreak;
        }
        if ($node instanceof SmartPunctuation && $this->o->quotes === null) {
            return Escape::text($this->o->smartTypography ? $node->glyph : $node->source);
        }
        if ($node instanceof FootnoteRef || $node instanceof InlineFootnote) {
            return $this->noteMark($node);
        }
        $html = $this->rare($node);
        if ($html !== null) {
            return $html;
        }
        if ($node instanceof Comment) {
            throw new CommentInList();
        }

        throw new UnsupportedNode();
    }

    /**
     * The inline kinds ordinary prose seldom holds, checked after the common ones; null for a kind it does not write.
     */
    private function rare(InlineContent $node): ?string
    {
        return match (true) {
            $node instanceof Image => $this->image($node),
            $node instanceof Span => $this->spans->span($node),
            $node instanceof Autolink => $this->autolink($node),
            $node instanceof Math => $this->math($node),
            $node instanceof NonBreakingSpace => '&nbsp;',
            $node instanceof Abbreviation => $this->spans->abbreviation($node),
            $node instanceof CaptionNumber => $node->n === null ? '#' : (string)$node->n,
            $node instanceof Xref => $this->xref($node),
            default => $this->rarer($node),
        };
    }

    /**
     * Raw and literal text, mentions, tags, symbols and the other text-like kinds; null for a kind it does not write.
     */
    private function rarer(InlineContent $node): ?string
    {
        return match (true) {
            $node instanceof RawInline => $this->rawInline($node),
            $node instanceof Mention, $node instanceof Tag => $this->social($node),
            $node instanceof Symbol => $node->attrs === null && $node->lang === null
                ? $this->o->symbols[$node->name] ?? Escape::text(':' . $node->name . ':')
                : '<span' . $this->aw->build([], null, $this->attrsOf($node->attrs), $node->lang, dir: $node->dir) . '>'
                    . ($this->o->symbols[$node->name] ?? Escape::text(':' . $node->name . ':')) . '</span>',
            $node instanceof LiteralInline => $node->attrs === null && $node->lang === null && $node->dir === null
                ? Escape::text($node->value)
                : '<span' . $this->aw->build([], null, $this->attrsOf($node->attrs), $node->lang, dir: $node->dir) . '>'
                    . Escape::text($node->value) . '</span>',
            $node instanceof SmallCaps => '<span'
                . $this->aw->build([], null, $this->attrsOf($node->attrs), $node->lang, ['smallcaps'], dir: $node->dir) . '>'
                . $this->inlines($node->children, true) . '</span>',
            $node instanceof CriticComment => '<span' . $this->aw->build(
                [],
                null,
                AttrWriter::revision('critic_comment', $this->attrsOf($node->attrs)),
                $node->lang,
                ['critic-comment'],
                dir: $node->dir,
            ) . '>' . Escape::text($node->value) . '</span>',
            default => null,
        };
    }

    /**
     * C2-H-100, C2-H-126: an inert span, or a link when `social` gives a URL. A resolver callback takes the engine
     * path, so it is never asked twice.
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    private function social(Mention|Tag $node): string
    {
        $mention = $node instanceof Mention;
        if (($mention ? $this->o->resolveMention : $this->o->resolveTag) !== null) {
            throw new UnsupportedNode();
        }
        $name = $node instanceof Mention ? $node->target : $node->name;
        $label = $node instanceof Mention && $node->label !== null ? $node->label : ($mention ? '@' : '#') . $name;
        $url = $this->linkDepth > 0 ? null : Social::url($this->o, $mention, $name);
        $class = $mention ? 'mention' : 'tag';
        $attrs = $this->attrsOf($node->attrs);
        if ($url === null) {
            return '<span' . $this->aw->build([], null, $attrs, $node->lang, [$class], dir: $node->dir) . '><strong>'
                . Escape::text($label) . '</strong></span>';
        }
        if (!UrlPolicy::passes($url, $this->o)) {
            // A denied destination is reported; the engine renderer owns the log.
            throw new UnsupportedNode();
        }
        $structural = [['href', $url]];
        $rel = $attrs === null ? null : $this->rel($attrs);
        if ($rel !== null) {
            $structural[] = ['rel', $rel];
        }
        $built = $this->aw->build($structural, null, $attrs, $node->lang, [$class], dir: $node->dir, element: 'a');
        // C2-H-011: on a mention or a tag the class stands first.
        if (preg_match('/ class="[^"]*"/', $built, $m) === 1) {
            $built = $m[0] . str_replace($m[0], '', $built);
        }

        return '<a' . $built . '>' . Escape::text($label) . '</a>';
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

        return $this->o->rawHtml ? $node->value : Escape::text($node->value);
    }

    /**
     * C2-H-080: an inline image with its definition's attributes merged; an unknown alt text writes no `alt`.
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    private function image(Image $node): string
    {
        if ($node->longDescription !== null) {
            $this->longImages[] = $node;
        }
        $src = $node->src;
        if ($src === null) {
            return $this->unresolvedImage($node);
        }
        if (!UrlPolicy::passes($src, $this->o)) {
            // A denied destination is reported; the engine renderer owns the log.
            throw new UnsupportedNode();
        }

        return '<img' . $this->imageAttributes($node, $src, $node->key === null ? null : $this->linkDefs[$node->key] ?? null)
            . ($this->o->xhtml ? ' />' : '>');
    }

    /**
     * `src`, `alt` and `title`, then the image's attributes over its definition's.
     */
    private function imageAttributes(Image $node, string $src, ?LinkReferenceDefinition $def): string
    {
        $attrs = $node->attrs === null ? null : $this->attrsOf($node->attrs);
        $structural = [['src', $src]];
        if ($node->alt !== null || $node->decorative === true) {
            $structural[] = ['alt', $node->alt ?? ''];
        }
        $tooltip = $def === null ? $node->tooltip : $def->tooltip;
        if ($tooltip !== null) {
            $structural[] = ['title', $tooltip];
        }
        $merged = $def?->attrs === null ? $attrs : $this->mergeDefinition($attrs, $def);
        $lang = $node->lang ?? ($def?->lang === null ? null : $this->definitionLanguage($def, $attrs));

        return $this->aw->build($structural, null, $merged, $lang, dir: $node->dir, element: 'img');
    }

    /**
     * C2-H-085: an unresolved image reference is its alt text in brackets and its label.
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    private function unresolvedImage(Image $node): string
    {
        if ($node->key === null) {
            throw new UnsupportedNode();
        }
        $out = '![' . Escape::text($node->alt ?? '') . ']' . match ($node->refForm) {
            'full' => '[' . Escape::text($node->key) . ']',
            'collapsed' => '[]',
            default => '',
        };

        return $out . Escape::text(InlineRenderer::attributeText($this->attrsOf($node->attrs), $node->lang));
    }

    /**
     * C2-H-073: an autolink writes its text; inside a link it writes no `<a>`.
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    private function autolink(Autolink $node): string
    {
        $text = Escape::text($node->text ?? $node->href);
        if ($this->linkDepth > 0) {
            return $text;
        }
        if (!UrlPolicy::passes($node->href, $this->o)) {
            // A denied destination is reported; the engine renderer owns the log.
            throw new UnsupportedNode();
        }
        $attrs = $node->attrs === null ? null : $this->attrsOf($node->attrs);
        $structural = [['href', $node->href]];
        $rel = $attrs === null ? null : $this->rel($attrs);
        if ($rel !== null) {
            $structural[] = ['rel', $rel];
        }

        return '<a' . $this->aw->build($structural, null, $attrs, $node->lang, dir: $node->dir, element: 'a') . '>' . $text . '</a>';
    }

    /**
     * C2-H-072, C2-H-151: inline or display math, with the number of a numbered equation.
     */
    private function math(Math $node): string
    {
        $out = '<span' . $this->aw->build(
            [],
            null,
            $this->attrsOf($node->attrs),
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
     * C2-H-087: a numbered mark links to its note; one inside a link moves behind it.
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    private function noteMark(FootnoteRef|InlineFootnote $node): string
    {
        $this->notes ??= new TypedNotes($this->document ?? throw new UnsupportedNode());
        $number = $node->number;
        $id = $this->notes->refId($node);
        if ($number === null || $id === null) {
            return $node instanceof InlineFootnote
                ? $this->inlines($node->children, true)
                : Escape::text('[^' . $node->key . ']' . InlineRenderer::attributeText($this->attrsOf($node->attrs), $node->lang));
        }
        $noteId = $this->notes->noteIds[$number];
        if ($node instanceof InlineFootnote) {
            $this->collectLongImages($node->children);
        }
        $structural = [['id', $id], ['href', '#' . $noteId], ['role', 'doc-noteref']];
        $mark = '<a' . $this->aw->build($structural, '', $this->attrsOf($node->attrs), element: 'a') . '><sup>' . $number . '</sup></a>';
        if ($this->linkDepth > 0) {
            $this->moved .= $mark;

            return '';
        }

        return $mark;
    }

    /**
     * The readonly form of engine attributes; none at all is null.
     */
    public function attributesOf(?Attrs $attrs): ?Attributes
    {
        if ($attrs === null || ($attrs->id === null && $attrs->classes === [] && $attrs->pairs === [])) {
            return null;
        }

        return new Attributes(
            $attrs->id,
            $attrs->classes === [] ? null : array_values($attrs->classes),
            $attrs->pairs === [] ? null : array_values($attrs->pairs),
        );
    }

    /**
     * The engine form of authored attributes, the value AttrWriter merges; null stays null.
     */
    public function attrsOf(?Attributes $attributes): ?Attrs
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

    /**
     * C2-H-010: an inline link with its destination and title; a link inside a link writes its text.
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    private function link(Link $node): string
    {
        $href = $node->href;
        if ($href === null) {
            return $this->unresolved($node);
        }
        if ($this->linkDepth > 0) {
            return $this->inlines($node->children, true);
        }
        if (!UrlPolicy::passes($href, $this->o)) {
            // A denied destination is reported; the engine renderer owns the log.
            throw new UnsupportedNode();
        }
        $attributes = $this->linkAttributes($node, $href, $node->key === null ? null : $this->linkDefs[$node->key] ?? null);
        // An exception ends the render, and the next render starts from fresh state, so no finally restores these.
        $this->linkDepth++;
        $inner = $this->inlines($node->children, true);
        $this->linkDepth--;
        if ($this->moved === '') {
            return '<a' . $attributes . '>' . $inner . '</a>';
        }
        // Only an outermost link writes `<a>`, so the marks moved so far are all its own.
        $moved = $this->moved;
        $this->moved = '';

        return '<a' . $attributes . '>' . $inner . '</a>' . $moved;
    }

    /**
     * C2-H-010: `href`, `title` and `rel`, then the reference's attributes over its definition's.
     */
    private function linkAttributes(Link $node, string $href, ?LinkReferenceDefinition $def): string
    {
        $attrs = $node->attrs === null ? null : $this->attrsOf($node->attrs);
        $merged = $def?->attrs === null ? $attrs : $this->mergeDefinition($attrs, $def);
        $structural = [['href', $href]];
        $tooltip = $def === null ? $node->tooltip : $def->tooltip;
        if ($tooltip !== null) {
            $structural[] = ['title', $tooltip];
        }
        $rel = $merged === null ? null : $this->rel($merged);
        if ($rel !== null) {
            $structural[] = ['rel', $rel];
        }
        $lang = $node->lang ?? ($def?->lang === null ? null : $this->definitionLanguage($def, $attrs));

        return $this->aw->build($structural, null, $merged, $lang, dir: $node->dir, element: 'a');
    }

    /**
     * The definition's attributes with the reference's keys in their place (oracle order).
     */
    private function mergeDefinition(?Attrs $attrs, ?LinkReferenceDefinition $def): ?Attrs
    {
        $merged = $this->attrsOf($def?->attrs);
        if ($merged === null) {
            return $attrs;
        }
        if ($attrs !== null) {
            foreach ($attrs->pairs as [$key]) {
                $merged->remove($key);
            }
            $merged->merge($attrs);
        }

        return $merged;
    }

    /**
     * A reference without its own language takes the definition's, unless it names a `lang` key.
     */
    private function definitionLanguage(?LinkReferenceDefinition $def, ?Attrs $attrs): ?string
    {
        foreach ($attrs->pairs ?? [] as [$key]) {
            if (strcasecmp($key, 'lang') === 0) {
                return null;
            }
        }

        return $def?->lang;
    }

    /**
     * C2-H-167: an authored `rel` becomes structural, its value filtered as an authored URL list.
     */
    private function rel(?Attrs &$attrs): ?string
    {
        $authored = $attrs?->get('rel');
        if ($authored === null) {
            return null;
        }
        $attrs = clone $attrs;
        $attrs->remove('rel');
        $words = preg_split('/[ \t\n\f\r]+/', $this->aw->filterValue('rel', $authored), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return $words === [] ? null : implode(' ', $words);
    }

    /**
     * C2-H-085: an unresolved reference is its brackets and label as text.
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    private function unresolved(Link $node): string
    {
        if ($node->key === null) {
            throw new UnsupportedNode();
        }
        $out = '[' . $this->inlines($node->children, true) . ']';
        $out .= match ($node->refForm) {
            'full' => '[' . Escape::text($node->key) . ']',
            'collapsed' => '[]',
            default => '',
        };

        return $out . Escape::text(InlineRenderer::attributeText($this->attrsOf($node->attrs), $node->lang));
    }

    /**
     * The images with long descriptions inside an inline footnote, whose content the mark does not write.
     *
     * @param array<\MarkupCarve\Carve\Ast\InlineContent> $nodes
     */
    private function collectLongImages(array $nodes): void
    {
        foreach ($nodes as $node) {
            if ($node instanceof Image && $node->longDescription !== null) {
                $this->longImages[] = $node;
            }
            $this->collectLongImages($node instanceof InlineFootnote ? $node->children : $this->plain->children($node));
        }
    }

    /**
     * C2-H-096, C2-H-097: a cross-reference links to its target with the target's text; inside a link it writes the
     * text alone. An unresolved one is its source.
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    private function xref(Xref $node): string
    {
        $href = $node->href;
        if ($href === null) {
            return Escape::text('</#' . $node->key . '>');
        }
        $this->xrefs ??= new TypedXrefs($this->document ?? throw new UnsupportedNode(), $this->o, $this->plain);
        $text = $this->xrefs->html($node->key, $this->o->xrefDisplay ? $node->display ?? '' : '') ?? Escape::text($node->key);
        $this->spans->spend(strlen($text));
        if ($this->linkDepth > 0) {
            return $text;
        }
        if (!UrlPolicy::passes($href, $this->o)) {
            // A denied destination is reported; the engine renderer owns the log.
            throw new UnsupportedNode();
        }

        return '<a' . $this->aw->build([['href', $href]], null, $this->attrsOf($node->attrs), $node->lang, dir: $node->dir, element: 'a')
            . '>' . $text . '</a>';
    }
}
