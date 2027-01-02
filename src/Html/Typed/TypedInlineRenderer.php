<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node as TypedNode;
use MarkupCarve\Carve\Ast\Node\Abbreviation;
use MarkupCarve\Carve\Ast\Node\Autolink;
use MarkupCarve\Carve\Ast\Node\Code;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\Delete;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Emphasis;
use MarkupCarve\Carve\Ast\Node\FootnoteRef;
use MarkupCarve\Carve\Ast\Node\HardBreak;
use MarkupCarve\Carve\Ast\Node\Highlight;
use MarkupCarve\Carve\Ast\Node\Image;
use MarkupCarve\Carve\Ast\Node\InlineFootnote;
use MarkupCarve\Carve\Ast\Node\Insert;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\LinkReferenceDefinition;
use MarkupCarve\Carve\Ast\Node\Math;
use MarkupCarve\Carve\Ast\Node\Mention;
use MarkupCarve\Carve\Ast\Node\NonBreakingSpace;
use MarkupCarve\Carve\Ast\Node\SmartPunctuation;
use MarkupCarve\Carve\Ast\Node\SnippetUse;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\Span;
use MarkupCarve\Carve\Ast\Node\Strike;
use MarkupCarve\Carve\Ast\Node\Strong;
use MarkupCarve\Carve\Ast\Node\Subscript;
use MarkupCarve\Carve\Ast\Node\Superscript;
use MarkupCarve\Carve\Ast\Node\Tag;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\Node\Underline;
use MarkupCarve\Carve\Ast\Node\Xref;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Diagnostics\DiagnosticCode;
use MarkupCarve\Carve\EngineOptions as Options;
use MarkupCarve\Carve\Html\AttrWriter;
use MarkupCarve\Carve\Html\Escape;
use MarkupCarve\Carve\Html\RenderLog;
use MarkupCarve\Carve\Html\UrlPolicy;
use MarkupCarve\Carve\Html\VerseText;
use MarkupCarve\Carve\Option\SoftBreak as SoftBreakOption;

/**
 * Inline readonly nodes to HTML, the output of InlineRenderer for the node kinds it covers (C2-H-072 to C2-H-101).
 *
 * @internal
 */
final class TypedInlineRenderer
{
    use TypedInlineLeaves;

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
     * @var array<int, string> Document-wide generated title ids for diff fragments.
     */
    public array $diffTitleIds = [];

    /**
     * The link definitions of each file of the document.
     */
    public ?TypedFileScopes $files = null;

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
     * The images whose descriptions have yet to be written by their containing block (C2-H-080).
     *
     * @var array<\MarkupCarve\Carve\Ast\Node\Image>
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

    /**
     * The roundtrip carriers of the copies an expanded view holds (C2-H-215), or null.
     */
    public ?TypedCopyCarriers $copyCarriers = null;

    /**
     * The same record with `roundtrip` off too: it knows the spans that hold a copy.
     */
    public ?TypedCopyCarriers $placedCopies = null;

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
     * @param \MarkupCarve\Carve\EngineOptions $o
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
     * @param int $from
     *
     * @return array<\MarkupCarve\Carve\Ast\Node\Image>
     */
    public function takeLongImages(int $from): array
    {
        $images = array_slice($this->longImages, $from);
        for ($remaining = count($images); $remaining > 0; --$remaining) {
            array_pop($this->longImages);
        }

        return $images;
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
        $checked = false;
        foreach ($nodes as $node) {
            if ($node instanceof Text) {
                $value = $node->value;
                $out .= strcspn($value, Escape::TEXT_SPECIAL) === strlen($value) ? $value : Escape::text($value);
            } elseif ($node instanceof SoftBreak) {
                $out .= $this->softBreak;
            } else {
                // Before the first node with content: writing nested content a second time doubles the cost at each depth.
                if (!$checked && $this->hasComment($nodes)) {
                    return count($nodes) === 1 ? '' : $this->withoutCommentLines($nodes, $nested);
                }
                $checked = true;
                $out .= $this->other($node);
            }
        }

        return $out;
    }

    /**
     * @param array<\MarkupCarve\Carve\Ast\InlineContent> $nodes
     */
    private function hasComment(array $nodes): bool
    {
        foreach ($nodes as $node) {
            if ($node instanceof Comment) {
                return true;
            }
        }

        return false;
    }

    /**
     * A node that is no plain text and no soft break; a loss while it is written names it.
     */
    public function other(InlineContent $node): string
    {
        if (!$this->log->tracking || !$node instanceof TypedNode) {
            $html = $this->otherContent($node);
        } else {
            $previous = $this->log->currentTyped;
            $from = count($this->log->losses);
            $this->log->currentTyped = $node;
            $html = $this->otherContent($node);
            $this->log->currentTyped = $previous;
            if (count($this->log->losses) > $from + 1) {
                $this->log->attributesFirst($node, $from);
            }
        }

        return $this->copyCarriers === null ? $html : $this->withCarriers($node, $html);
    }

    /**
     * C2-H-215: the element of a copy in an expanded view carries the carriers of its use.
     */
    private function withCarriers(InlineContent $node, string $html): string
    {
        if (!$node instanceof Node || $this->copyCarriers === null || $this->profile?->allowsInline($node) === false) {
            return $html;
        }

        return $this->copyCarriers->on($node, $html);
    }

    /**
     * The number of the innermost copy around a note mark or link under `roundtrip`, or null.
     */
    private function copyAround(Node $node): ?int
    {
        return $this->copyCarriers !== null ? $this->copyCarriers->copyOf($node) : $this->snippets?->currentCopy();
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
        if ($node instanceof SmartPunctuation) {
            return Escape::text($this->plain->of([$node]));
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
     */
    private function link(Link $node): string
    {
        $href = $this->resolution->destination($node);
        if ($href === null) {
            return $this->unresolved($node);
        }
        if ($this->profile !== null && !$this->profile->headings) {
            // C2-H-177: a reference to a degraded heading writes as unresolved; a transformed one keeps its spelling.
            $frozen = $node->data === null ? null : $this->frozenLink($node, $node->data);
            if ($frozen !== null) {
                return $frozen;
            }
            if ($node->key !== null && $this->definition($node) === null) {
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
        $attributes = $this->linkAttributes($node, $href, $this->definition($node));
        // An exception ends the render, and the next render starts from fresh state, so no finally restores these.
        $this->linkDepth++;
        $this->linkCopy = $this->o->roundtrip ? $this->copyAround($node) : null;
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
     * The destination of a link outside any other, or null where it writes its spelling (C2-H-085, C2-H-177).
     */
    public function writtenDestination(Link $node): ?string
    {
        $href = $this->resolution->destination($node);
        if ($href === null || $this->profile === null || $this->profile->headings) {
            return $href;
        }
        $frozen = $node->data !== null && $this->frozenLink($node, $node->data) !== null;

        return $frozen || ($node->key !== null && $this->definition($node) === null) ? null : $href;
    }

    /**
     * The definition that a reference resolves to: the first file that defines the key decides (C2-N-054).
     */
    private function definition(Link|Image $node): ?LinkReferenceDefinition
    {
        if ($node->key === null) {
            return null;
        }

        return $this->resolution->resolvesDefinition($node)
            ? $this->resolution->definition($node) : $this->files?->of($node)->link($node->key);
    }

    /**
     * C2-W-138: a denied destination of a reference stands in the definition, which the render alone looks up.
     *
     * @param list<\MarkupCarve\Carve\Html\RenderLoss> $losses
     *
     * @return list<\MarkupCarve\Carve\Html\RenderLoss>
     */
    public function withDefinitions(array $losses): array
    {
        foreach ($losses as $loss) {
            $node = $loss->code === DiagnosticCode::DestinationDenied->value ? $loss->at : null;
            if ($node instanceof Link || $node instanceof Image) {
                $loss->definition = $this->definition($node);
            }
        }

        return $losses;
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
