<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use MarkupCarve\Carve\Ast\Enum\RefForm;
use MarkupCarve\Carve\Ast\Generated\Abbreviation;
use MarkupCarve\Carve\Ast\Generated\Autolink;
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
use MarkupCarve\Carve\Ast\Generated\LinkReferenceDefinition;
use MarkupCarve\Carve\Ast\Generated\Math;
use MarkupCarve\Carve\Ast\Generated\Mention;
use MarkupCarve\Carve\Ast\Generated\NonBreakingSpace;
use MarkupCarve\Carve\Ast\Generated\SmartPunctuation;
use MarkupCarve\Carve\Ast\Generated\SnippetUse;
use MarkupCarve\Carve\Ast\Generated\SoftBreak;
use MarkupCarve\Carve\Ast\Generated\Span;
use MarkupCarve\Carve\Ast\Generated\Strike;
use MarkupCarve\Carve\Ast\Generated\Strong;
use MarkupCarve\Carve\Ast\Generated\Subscript;
use MarkupCarve\Carve\Ast\Generated\Superscript;
use MarkupCarve\Carve\Ast\Generated\Tag;
use MarkupCarve\Carve\Ast\Generated\Text;
use MarkupCarve\Carve\Ast\Generated\Underline;
use MarkupCarve\Carve\Ast\Generated\Xref;
use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\Node as TypedNode;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Generated\Option\SoftBreak as SoftBreakOption;
use MarkupCarve\Carve\Html\AttributeText;
use MarkupCarve\Carve\Html\AttrWriter;
use MarkupCarve\Carve\Html\Escape;
use MarkupCarve\Carve\Html\RenderLog;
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
     * The `data-carve-ref-attrs` value of each definition, by object id.
     *
     * @var array<int, string>
     */
    private array $definitionText = [];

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
     * Under `roundtrip`, the number of the copy the link being written stands in (C2-H-215).
     */
    private ?int $linkCopy = null;

    /**
     * The document being written, for the notes its first mark asks for.
     */
    public ?Document $document = null;

    /**
     * The targets of the tree the written document is a fragment of.
     */
    public ?TypedXrefs $targets = null;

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

    private TypedLeaves $leaves;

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

    /**
     * The render profile, unless it is `full`.
     */
    public ?TypedProfile $profile = null;

    /**
     * How many snippet copies are being written: a copy carries no authored id (C2-N-092).
     */
    public int $copies = 0;

    public ?TypedSnippets $snippets = null;

    public ?TypedHeadingIds $headingIds = null;

    public ?TypedExtensionRenderer $extensionRenderer = null;

    /**
     * The parse saw a snippet definition or use.
     */
    public bool $snippetNodes = true;

    /**
     * The inlines of a cell paragraph are written: a snippet use there feeds no id, number or label (C2-N-090).
     */
    public bool $cellText = false;

    public readonly string $softBreak;

    private string $hardBreak;

    /**
     * @param \MarkupCarve\Carve\Options $o
     * @param \MarkupCarve\Carve\Html\AttrWriter $aw
     * @param \MarkupCarve\Carve\Html\RenderLog $log
     * @param \MarkupCarve\Carve\Html\Typed\TypedResolution $resolution The resolve results the render reads.
     */
    public function __construct(
        private Options $o,
        private AttrWriter $aw,
        public readonly RenderLog $log,
        public readonly TypedResolution $resolution,
    ) {
        $this->spans = new TypedSpans($o, $aw, $this);
        $this->leaves = new TypedLeaves($o, $aw, $this);
        $this->plain = new TypedPlainText(!$o->smartTypography, $o->smartTypography ? $o->quotes : null, resolution: $resolution);
        $this->hardBreak = $o->xhtml ? "<br />\n" : "<br>\n";
        $this->softBreak = match ($o->softBreak) {
            SoftBreakOption::Br => $this->hardBreak,
            SoftBreakOption::Space => ' ',
            SoftBreakOption::Newline => "\n",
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
        if ($this->profile !== null) {
            return $this->profile->inlines($this, $nodes, $nested);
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
     * A node that is no plain text and no soft break, under the profile if there is one.
     */
    private function inlineNode(InlineContent $node): string
    {
        return $this->profile === null ? $this->other($node) : $this->profile->inline($this, $node);
    }

    /**
     * C2-H-043: one line of a line block, its whitespace kept. Text inside an element is never the lead of its line.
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
        // C2-H-069: a comment writes nothing, and one line break beside a line of comments only is not written.
        $list = count($nodes) > 1 ? $this->dropCommentLineBreaks($nodes, $nested, $this->profile) : $nodes;
        foreach ($list as $node) {
            $written = strlen($out);
            $out .= match (true) {
                $node instanceof Text => $verseText->write($node->value, $this->verseLead),
                $node instanceof SoftBreak => $this->softBreak,
                $node instanceof Comment => $this->profile?->comment($this, $node) ?? '',
                default => $this->inlineNode($node),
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
    public function withoutCommentLines(array $nodes, bool $nested): string
    {
        if ($this->moved !== '' || $this->snippets?->holds($nodes) === true) {
            // A note mark the first pass moved behind the link would move twice; a use's copy joins the lines.
            throw new UnsupportedNode();
        }
        $out = '';
        foreach ($this->dropCommentLineBreaks($nodes, $nested) as $node) {
            if ($node instanceof Text) {
                $out .= Escape::text($node->value);
            } elseif ($node instanceof SoftBreak) {
                $out .= $this->softBreak;
            } elseif (!$node instanceof Comment) {
                $out .= $this->inlineNode($node);
            }
        }

        return $out;
    }

    /**
     * C2-H-069: one line break beside each line that holds only comments is not written, judged in this list alone.
     *
     * @param array<\MarkupCarve\Carve\Ast\InlineContent> $nodes
     * @param bool $nested
     * @param \MarkupCarve\Carve\Html\Typed\TypedProfile|null $profile
     *
     * @return array<\MarkupCarve\Carve\Ast\InlineContent>
     */
    public function dropCommentLineBreaks(array $nodes, bool $nested, ?TypedProfile $profile = null): array
    {
        $drop = [];
        $count = count($nodes);
        $lineStart = 0;
        for ($i = 0; $i <= $count; $i++) {
            if ($i < $count && !$nodes[$i] instanceof SoftBreak && !$nodes[$i] instanceof HardBreak) {
                continue;
            }
            // Under a profile, only a break the profile admits is dropped.
            if ($this->commentOnly($nodes, $lineStart, $i)) {
                if ($i < $count && ($lineStart > 0 || !$nested) && $profile?->allowsInline($nodes[$i]) !== false) {
                    $drop[$i] = true;
                } elseif (
                    $i === $count && $lineStart > 0 && !$nested && $profile?->allowsInline($nodes[$lineStart - 1]) !== false
                ) {
                    $drop[$lineStart - 1] = true;
                }
            }
            $lineStart = $i + 1;
        }

        return $drop === [] ? $nodes : array_values(array_diff_key($nodes, $drop));
    }

    /**
     * A node that is no plain text and no soft break; a loss while it is written names it.
     */
    public function other(InlineContent $node): string
    {
        if (!$this->log->tracking) {
            return $this->otherContent($node);
        }
        $previous = $this->log->currentTyped;
        $this->log->currentTyped = $node instanceof TypedNode ? $node : null;
        $html = $this->otherContent($node);
        $this->log->currentTyped = $previous;

        return $html;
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

    private function code(Code $node): string
    {
        $attrs = $node->attrs === null && $node->lang === null && $node->dir === null
            ? '' : $this->aw->build([], null, $this->attrsOf($node->attrs), $node->lang, dir: $node->dir?->value);

        return '<code' . $attrs . '>' . Escape::text($node->value) . '</code>';
    }

    private function otherContent(InlineContent $node): string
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
                dir: $node->dir?->value,
            );

            return '<' . $tag . $attrs . '>' . $this->inlines($node->children, true) . '</' . $tag . '>';
        }
        if ($node instanceof Code) {
            return $this->code($node);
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
        if ($node instanceof SnippetUse) {
            return ($this->snippets ?? throw new UnsupportedNode())->inline($node, $this->verse);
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
            $node instanceof Math => $this->leaves->math($node),
            $node instanceof NonBreakingSpace => '&nbsp;',
            $node instanceof Abbreviation => $this->spans->abbreviation($node),
            $node instanceof Xref => $this->xref($node),
            $node instanceof Mention, $node instanceof Tag => $this->social($node),
            default => $this->leaves->of($node),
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
        $url = $this->linkDepth > 0 || $this->profile?->links === false ? null : Social::url($this->o, $mention, $name);
        $class = $mention ? 'mention' : 'tag';
        $attrs = $this->attrsOf($node->attrs);
        if ($url === null) {
            return '<span' . $this->aw->build([], null, $attrs, $node->lang, [$class], dir: $node->dir?->value) . '><strong>'
                . Escape::text($label) . '</strong></span>';
        }
        $url = $this->destination($url, $node, null);
        $structural = [['href', $url]];
        $rel = $attrs === null && $this->profile === null ? null : $this->rel($attrs);
        if ($rel !== null) {
            $structural[] = ['rel', $rel];
        }
        $built = $this->aw->build($structural, null, $attrs, $node->lang, [$class], dir: $node->dir?->value, element: 'a');
        // C2-H-011: on a mention or a tag the class stands first.
        if (preg_match('/ class="[^"]*"/', $built, $m) === 1) {
            $built = $m[0] . str_replace($m[0], '', $built);
        }

        return '<a' . $built . '>' . Escape::text($label) . '</a>';
    }

    /**
     * C2-H-080: an inline image with its definition's attributes merged; an unknown alt text writes no `alt`.
     */
    private function image(Image $node): string
    {
        if ($node->longDescription !== null) {
            $this->longImages[] = $node;
        }
        $src = $this->resolution->destination($node);
        if ($src === null) {
            return $this->unresolvedImage($node);
        }
        $src = $this->destination($src, $node, 'src');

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
        $tooltip = $def === null ? $this->resolution->tooltip($node) : $def->tooltip;
        if ($tooltip !== null) {
            $structural[] = ['title', $tooltip];
        }
        if ($this->o->roundtrip && $node->key !== null) {
            array_push($structural, ...$this->refCarriers($node->key, $node->refForm, $def));
        }
        $merged = $def?->attrs === null ? $attrs : $this->mergeDefinition($attrs, $def);
        $lang = $node->lang ?? ($def?->lang === null ? null : $this->definitionLanguage($def, $attrs));

        return $this->aw->build($structural, null, $merged, $lang, dir: $node->dir?->value, element: 'img');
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
            RefForm::Full => '[' . Escape::text($node->key) . ']',
            RefForm::Collapsed => '[]',
            default => '',
        };

        return $out . Escape::text(AttributeText::of($this->attrsOf($node->attrs), $node->lang));
    }

    /**
     * C2-H-073: an autolink writes its text; inside a link it writes no `<a>`.
     */
    private function autolink(Autolink $node): string
    {
        $text = Escape::text($node->text ?? $node->href);
        if ($this->linkDepth > 0) {
            return $text;
        }
        if ($this->profile?->writesAsText($node->href, $this->o) === true) {
            $this->destination($node->href, $node, 'href');

            return $text;
        }
        $href = $this->destination($node->href, $node, 'href');
        $attrs = $node->attrs === null ? null : $this->attrsOf($node->attrs);
        $structural = [['href', $href]];
        $rel = $attrs === null && $this->profile === null ? null : $this->rel($attrs);
        if ($rel !== null) {
            $structural[] = ['rel', $rel];
        }
        if ($this->o->roundtrip) {
            $structural[] = ['data-carve-autolink', null];
        }

        $open = '<a' . $this->aw->build($structural, null, $attrs, $node->lang, dir: $node->dir?->value, element: 'a') . '>';

        return $open . $text . '</a>';
    }

    /**
     * The notes of the document, numbered at the first need.
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    public function notes(): TypedNotes
    {
        $doc = $this->document ?? throw new UnsupportedNode();
        $view = $this->extensionRenderer?->view;

        return $this->notes ??= new TypedNotes(
            $doc,
            $this->headingIds,
            $this->snippetNodes,
            $this->resolution,
            $view,
            $this->profile?->notes !== false,
        );
    }

    /**
     * C2-H-087: a numbered mark links to its note; one inside a link moves behind it.
     */
    private function noteMark(FootnoteRef|InlineFootnote $node): string
    {
        $notes = $this->notes();
        $id = $notes->refId($node);
        $number = $this->resolution->noteNumber($node);
        if ($number === null || $id === null) {
            return $node instanceof InlineFootnote
                ? $this->inlines($node->children, true)
                : Escape::text('[^' . $node->key . ']' . AttributeText::of($this->attrsOf($node->attrs), $node->lang));
        }
        $noteId = $notes->noteIds[$number];
        if ($node instanceof InlineFootnote) {
            $this->collectLongImages($node->children);
        }
        $structural = [['id', $id], ['href', '#' . $noteId], ['role', 'doc-noteref']];
        if ($this->o->roundtrip && $node instanceof FootnoteRef) {
            $structural[] = ['data-carve-footnote-label', $node->key];
        }
        // C2-H-215: a mark that moves out of the copy of a use behind a link outside it names that use.
        $copy = $this->o->roundtrip && $this->linkDepth > 0 ? $this->snippets?->currentCopy() : null;
        if ($copy !== null && $copy !== $this->linkCopy) {
            $structural[] = ['data-carve-snippet-mark', (string)$copy];
        }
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
        if ($this->copies > 0 && $attributes->classes === null && $attributes->keyValues === null) {
            // C2-N-092: a copy drops its authored id, and attributes left with nothing else.
            return null;
        }
        $attrs = new Attrs();
        $attrs->id = $this->copies > 0 ? null : $attributes->id;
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
        $href = $this->resolution->destination($node);
        if ($href === null) {
            return $this->unresolved($node);
        }
        if ($this->profile !== null && !$this->profile->headings) {
            // C2-H-177: a reference to a degraded heading writes as unresolved; a transformed one keeps its spelling.
            if ($node->data !== null) {
                throw new UnsupportedNode();
            }
            if ($node->key !== null && !isset($this->linkDefs[$node->key])) {
                return $this->unresolved($node);
            }
        }
        if ($this->linkDepth > 0) {
            return $this->inlines($node->children, true);
        }
        if ($this->profile?->writesAsText($href, $this->o) === true) {
            $this->destination($href, $node, 'href');

            return Escape::text($this->profile->text($node, $this->plain, $this));
        }
        $href = $this->destination($href, $node, 'href');
        $attributes = $this->linkAttributes($node, $href, $node->key === null ? null : $this->linkDefs[$node->key] ?? null);
        // An exception ends the render, and the next render starts from fresh state, so no finally restores these.
        $this->linkDepth++;
        $this->linkCopy = $this->o->roundtrip ? $this->snippets?->currentCopy() : null;
        $inner = $this->inlines($node->children, true);
        $this->linkDepth--;
        $this->linkCopy = null;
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
        $tooltip = $def === null ? $this->resolution->tooltip($node) : $def->tooltip;
        if ($tooltip !== null) {
            $structural[] = ['title', $tooltip];
        }
        $rel = $merged === null && $this->profile === null ? null : $this->rel($merged);
        if ($rel !== null) {
            $structural[] = ['rel', $rel];
        }
        if ($this->o->roundtrip && $node->key !== null) {
            array_push($structural, ...$this->refCarriers($node->key, $node->refForm, $def));
        }
        $lang = $node->lang ?? ($def?->lang === null ? null : $this->definitionLanguage($def, $attrs));

        return $this->aw->build($structural, null, $merged, $lang, dir: $node->dir?->value, element: 'a');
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
        $words = [];
        if ($authored !== null) {
            $attrs = clone $attrs;
            $attrs->remove('rel');
            $words = preg_split('/[ \t\n\f\r]+/', $this->aw->filterValue('rel', $authored), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        }
        // C2-H-167: then the profile's words not among them.
        foreach ($this->profile === null ? [] : $this->profile->rel as $word) {
            if (!in_array($word, $words, true)) {
                $words[] = $word;
            }
        }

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
            RefForm::Full => '[' . Escape::text($node->key) . ']',
            RefForm::Collapsed => '[]',
            default => '',
        };

        return $out . Escape::text(AttributeText::of($this->attrsOf($node->attrs), $node->lang));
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
     * C2-H-165: the text a degraded cross-reference writes: its target's text, or its source when unresolved.
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    public function xrefText(Xref $node): string
    {
        if ($this->resolution->xrefHref($node) === null) {
            return '</#' . $node->key . '>';
        }
        $this->xrefs ??= $this->targets ?? $this->xrefsOf($this->document ?? throw new UnsupportedNode());

        return $this->xrefs->plain($node->key, $this->o->xrefDisplay ? $node->display->value ?? '' : '') ?? $node->key;
    }

    public function xrefsOf(Document $doc): TypedXrefs
    {
        return new TypedXrefs($doc, $this->o, $this->plain, $this->resolution, $this->extensionRenderer?->view);
    }

    /**
     * C2-H-096, C2-H-097: a cross-reference links to its target with the target's text; inside a link it writes the
     * text alone. An unresolved one is its source.
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    private function xref(Xref $node): string
    {
        $href = $this->resolution->xrefHref($node);
        if ($href === null) {
            return Escape::text('</#' . $node->key . '>');
        }
        $this->xrefs ??= $this->targets ?? $this->xrefsOf($this->document ?? throw new UnsupportedNode());
        $text = $this->xrefs->html($node->key, $this->o->xrefDisplay ? $node->display->value ?? '' : '') ?? Escape::text($node->key);
        if (!$this->spans->fits(strlen($text))) {
            $text = Escape::text($node->key);
        }
        if ($this->linkDepth > 0) {
            return $text;
        }
        $href = $this->destination($href, $node, 'href');

        $structural = $this->o->roundtrip ? [['href', $href], ['data-carve-xref', null]] : [['href', $href]];

        return '<a' . $this->aw->build($structural, null, $this->attrsOf($node->attrs), $node->lang, dir: $node->dir?->value, element: 'a')
            . '>' . $text . '</a>';
    }

    /**
     * C2-H-139: the label and form of a reference, which `roundtrip` keeps; C2-H-224: what the definition merged in, so
     * an import can give it back to the definition.
     *
     * @return array<array{0: string, 1: string|null}>
     */
    private function refCarriers(string $key, ?RefForm $refForm, ?LinkReferenceDefinition $def): array
    {
        $out = match ($refForm) {
            RefForm::Collapsed => [['data-carve-ref', $key], ['data-carve-ref-collapsed', null]],
            RefForm::Shortcut => [['data-carve-ref', $key], ['data-carve-ref-shortcut', null]],
            default => [['data-carve-ref', $key]],
        };
        $given = $def === null ? '' : $this->definitionText[spl_object_id($def)]
            ??= AttributeText::of($def->attrs === null ? null : $this->attrsOf($def->attrs), $def->lang);
        if ($given !== '') {
            $out[] = ['data-carve-ref-attrs', $given];
        }

        return $out;
    }

    /**
     * C2-H-128: a denied destination is written empty and reported, naming the node's destination field.
     */
    private function destination(string $url, TypedNode $node, ?string $field): string
    {
        if (UrlPolicy::passes($url, $this->o)) {
            return $url;
        }
        if ($this->log->tracking) {
            $this->log->loss('destination-denied', 'error', variant: $node instanceof Image ? 1 : 0, field: $field, at: $node);
        }

        return '';
    }
}
