<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use MarkupCarve\Carve\Ast\BlockContent;
use MarkupCarve\Carve\Ast\Generated\AbbreviationDef;
use MarkupCarve\Carve\Ast\Generated\Admonition;
use MarkupCarve\Carve\Ast\Generated\BlockQuote;
use MarkupCarve\Carve\Ast\Generated\CodeBlock;
use MarkupCarve\Carve\Ast\Generated\Comment;
use MarkupCarve\Carve\Ast\Generated\DefinitionList;
use MarkupCarve\Carve\Ast\Generated\Directive;
use MarkupCarve\Carve\Ast\Generated\Div;
use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Generated\FigureGroup;
use MarkupCarve\Carve\Ast\Generated\Footnote;
use MarkupCarve\Carve\Ast\Generated\Frontmatter;
use MarkupCarve\Carve\Ast\Generated\HardBreak;
use MarkupCarve\Carve\Ast\Generated\Heading;
use MarkupCarve\Carve\Ast\Generated\IncludeNode;
use MarkupCarve\Carve\Ast\Generated\LineBlock;
use MarkupCarve\Carve\Ast\Generated\LinkReferenceDefinition;
use MarkupCarve\Carve\Ast\Generated\ListItem;
use MarkupCarve\Carve\Ast\Generated\ListNode;
use MarkupCarve\Carve\Ast\Generated\Paragraph;
use MarkupCarve\Carve\Ast\Generated\RawBlock;
use MarkupCarve\Carve\Ast\Generated\SnippetDefinition;
use MarkupCarve\Carve\Ast\Generated\SnippetUse;
use MarkupCarve\Carve\Ast\Generated\SoftBreak;
use MarkupCarve\Carve\Ast\Generated\Table;
use MarkupCarve\Carve\Ast\Generated\ThematicBreak;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Ast\Value\ListNodeMarkerOrdered;
use MarkupCarve\Carve\Ast\Value\Position;
use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Generated\Option\RenderProfile;
use MarkupCarve\Carve\Html\AttrWriter;
use MarkupCarve\Carve\Html\Escape;
use MarkupCarve\Carve\Html\RenderLog;
use MarkupCarve\Carve\OptionError;
use MarkupCarve\Carve\Options;
use MarkupCarve\Carve\Snippet\Expander;

/**
 * The HTML of a readonly tree, read from its nodes with no engine tree in between. It covers the block and inline
 * kinds of ordinary prose; for any other node or setting `render()` returns null and the caller takes the engine path,
 * which writes the same bytes. Each block mirrors its HtmlRenderer method (C2-H-001 to C2-H-061).
 *
 * @internal
 */
final class TypedHtmlRenderer
{
    /**
     * @var array<int, string>
     */
    private array $pads = [];

    private TypedInlineRenderer $inline;

    private TypedTableRenderer $tables;

    private TypedFigures $figures;

    private TypedTaskItems $tasks;

    private TypedIncludes $includes;

    private TypedContainers $containers;

    private TypedCarriers $carriers;

    private AttrWriter $aw;

    private RenderLog $log;

    private bool $used = false;

    private bool $includesExpanded = true;

    /**
     * `sourceLines` is set and the document kept its positions.
     */
    private bool $lines = false;

    /**
     * Every loss sends the render to the engine path: under `strictLosses`, or for a caller that reports losses.
     */
    private bool $strict = false;

    /**
     * The code blocks of this render for the `codeBlockRenderer`, with their default HTML.
     *
     * @var array<array{0: \MarkupCarve\Carve\Ast\Generated\CodeBlock, 1: string}>
     */
    private array $hosted = [];

    private ?TypedPlainText $glyphs = null;

    /**
     * Set under a profile other than `full`.
     */
    private ?TypedDegrade $degrade = null;

    public function __construct(public readonly Options $o)
    {
        $this->start();
    }

    /**
     * Fresh per-render state: the loss log, the link definitions, the notes and the open links of one document.
     */
    private function start(): void
    {
        $this->log = new RenderLog();
        $this->degrade = null;
        $this->aw = new AttrWriter($this->o, $this->log);
        $this->inline = new TypedInlineRenderer($this->o, $this->aw);
        $this->figures = new TypedFigures($this, $this->inline, $this->aw);
        $this->tables = new TypedTableRenderer($this, $this->figures, $this->inline, $this->aw);
        $this->tasks = new TypedTaskItems($this, $this->inline, $this->aw);
        $this->includes = new TypedIncludes($this);
        $this->containers = new TypedContainers($this, $this->inline, $this->aw);
        $this->carriers = new TypedCarriers($this->o, $this->aw);
    }

    /**
     * The HTML of `$doc`, or null when a node or an option needs the engine renderer. `$doc` must be resolved with
     * the heading ids of the options (an unchanged `parse()` result); nothing here resolves it again.
     */

    /**
     * @param \MarkupCarve\Carve\Ast\Generated\Document $doc
     * @param bool $includes The document may hold expanded includes; a typed parse never does.
     * @param bool $lossless Give up on any loss, as under `strictLosses`, so the caller can report none.
     */
    public function render(Document $doc, bool $includes = true, bool $lossless = false): ?string
    {
        if (!$this->supports()) {
            return null;
        }
        if ($this->used) {
            $this->start();
        }
        $this->used = true;
        $this->hosted = [];
        $this->includesExpanded = $includes;
        $this->lines = $this->o->sourceLines;
        $this->strict = $lossless || $this->o->strictLosses;
        $gc = gc_enabled();
        gc_disable();
        try {
            $html = $this->document($doc);
            // A loss under `strictLosses` is the engine path's to report and to count against `allowLosses`.
            if ($this->strict && $this->log->count() > 0) {
                return null;
            }

            return $this->hosted === [] ? $html : $this->withHostedCode($html);
        } catch (UnsupportedNode) {
            return null;
        } finally {
            if ($gc) {
                gc_enable();
            }
        }
    }

    private function supports(): bool
    {
        $o = $this->o;

        return $o->extensions === [] && $o->rendered === []
            && ($o->codeBlockRenderer === null || $o->typedCodeBlockRenderer !== null) && !$o->listTable
            && $o->adapter === 'generic';
    }

    public function pad(int $depth): string
    {
        return $this->pads[$depth] ??= str_repeat('  ', $depth);
    }

    /**
     * C2-H-005, C2-H-008: child blocks one level in, an empty body as one empty line.
     *
     * @param string $open
     * @param string $close
     * @param array<string> $children
     * @param int $depth
     */
    public function container(string $open, string $close, array $children, int $depth): string
    {
        $pad = $this->pad($depth);
        if ($children === []) {
            return $pad . $open . "\n\n" . $pad . $close;
        }

        return $pad . $open . "\n" . implode("\n", $children) . "\n" . $pad . $close;
    }

    /**
     * HtmlRenderer::attrs() for a block element: nothing when the node and the caller add nothing.
     *
     * @param \MarkupCarve\Carve\Ast\Value\Attributes|null $attributes
     * @param string|null $lang
     * @param string|null $dir
     * @param array<array{0: string, 1: string|null}> $structural
     * @param array{decl?: string, first?: bool, align?: bool} $style
     * @param int|null $line
     *
     * @return string
     */
    public function attrs(
        ?Attributes $attributes,
        ?string $lang,
        ?string $dir,
        array $structural = [],
        array $style = [],
        ?int $line = null,
    ): string {
        if ($attributes === null && $lang === null && $dir === null && $structural === [] && !isset($style['decl']) && $line === null) {
            return '';
        }

        return $this->aw->build($structural, null, $this->inline->attrsOf($attributes), $lang, style: $style, sourceLine: $line, dir: $dir);
    }

    /**
     * C2-H-016: the source line a block element carries under `sourceLines`, the first line of its node.
     */
    public function line(?Position $pos): ?int
    {
        return $this->lines ? $pos?->startLine : null;
    }

    /**
     * C2-H-001, C2-H-026, C2-H-027: under `sections` a heading opens a section that ends at the next heading of its
     * level or above.
     */
    private function document(Document $doc): string
    {
        $this->inline->document = $doc;
        $this->inline->spans->derivedRemaining = Expander::budgetFor(max(0, $doc->srcByteLength ?? 0));
        $this->inline->spans->strict = $this->strict;
        $this->useProfile($doc);
        $this->inline->snippets = new TypedSnippets($doc, $this, $this->inline, $this->strict);
        [$definitions, $placing] = $this->documentFacts($doc);
        $templates = $this->abbreviationTemplates($doc);
        $out = [];
        $open = [];
        foreach ($this->expanded($doc->children) as $child) {
            if ($templates?->take($child, count($open), $out) === true) {
                continue;
            }
            if ($child instanceof Heading && $this->opensSection($child)) {
                $this->section($child, $open, $out);

                continue;
            }
            if ($child === $placing) {
                array_push($out, ...(new TypedNoteRenderer($this, $this->inline, $this->aw))->place($child, count($open)));

                continue;
            }
            $html = $this->block($child, count($open));
            if ($html !== null) {
                $out[] = $html;
            }
        }
        $templates?->flush(count($open), $out);
        while ($open !== []) {
            array_pop($open);
            $out[] = $this->pad(count($open)) . '</section>';
        }
        $section = $placing === null ? $this->notesSection($doc, $definitions) : null;
        if ($section !== null) {
            $out[] = $section;
        }

        return implode("\n", $out);
    }

    /**
     * C2-H-093: the notes after the document's blocks, where no directive placed them. A profile that admits no part
     * of the notes writes none (C2-H-165).
     */
    private function notesSection(Document $doc, bool $definitions): ?string
    {
        if ($this->inline->profile?->notes === false) {
            return null;
        }
        // A mark inside a definition no mark reaches still numbers its note (RenderState scans the whole tree).
        if ($this->inline->notes === null && $definitions) {
            $this->inline->notes = new TypedNotes($doc);
        }
        if ($this->inline->notes === null || $this->inline->notes->notes === []) {
            return null;
        }

        return (new TypedNoteRenderer($this, $this->inline, $this->aw))->section($this->inline->notes);
    }

    /**
     * The link definitions of the document's blocks (C2-B-085), whether one of them is a footnote, and the first
     * `footnotes` directive among them, which places the notes (C2-H-093).
     *
     * @return array{0: bool, 1: \MarkupCarve\Carve\Ast\Generated\Directive|null}
     */
    private function documentFacts(Document $doc): array
    {
        $definitions = false;
        $placing = null;
        // A profile that admits no part of the notes numbers none and places none (C2-H-165).
        $notes = $this->inline->profile?->notes !== false;
        foreach ($doc->children as $child) {
            if ($child instanceof LinkReferenceDefinition) {
                $this->inline->linkDefs[$child->key] ??= $child;
            }
            $definitions = $definitions || ($notes && $child instanceof Footnote);
            if ($notes && $placing === null && $child instanceof Directive && $child->kind === 'footnotes') {
                $placing = $child;
            }
        }

        return [$definitions, $placing];
    }

    /**
     * C2-H-178: under `roundtrip` the templates of the abbreviation definitions among the document's blocks.
     */
    private function abbreviationTemplates(Document $doc): ?TypedAbbreviationTemplates
    {
        if (!$this->o->roundtrip) {
            return null;
        }
        $own = [];
        foreach ($doc->children as $child) {
            if ($child instanceof AbbreviationDef) {
                $own[spl_object_id($child)] = true;
            }
        }

        return $own === [] ? null : new TypedAbbreviationTemplates($own, $this, $this->inline, $this->log);
    }

    /**
     * C2-H-026, C2-H-027: a heading closes the open sections of its level or below and opens its own.
     *
     * @param \MarkupCarve\Carve\Ast\Generated\Heading $heading
     * @param array<int> $open The levels of the open sections.
     * @param array<string> $out
     */
    private function section(Heading $heading, array &$open, array &$out): void
    {
        $level = $this->level($heading);
        while ($open !== [] && end($open) >= $level) {
            array_pop($open);
            $out[] = $this->pad(count($open)) . '</section>';
        }
        $out[] = $this->pad(count($open)) . '<section' . $this->carriers->section($heading) . '>';
        $open[] = $level;
        $out[] = $this->heading($heading, count($open), true);
    }

    /**
     * C2-H-026: under `sections` a heading the profile does not degrade opens a section.
     */
    private function opensSection(Heading $heading): bool
    {
        return $this->o->sections && $this->inline->profile?->degrades($heading) !== true;
    }

    /**
     * C2-H-165: a profile other than `full` whose degraded nodes this renderer writes as the engine does.
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    private function useProfile(Document $doc): void
    {
        if ($this->o->profile === RenderProfile::Full->value) {
            return;
        }
        $profile = new TypedProfile($this->o->profile);
        if (!$profile->admits($doc, $this->strict)) {
            throw new UnsupportedNode();
        }
        $this->inline->profile = $profile;
        $this->degrade = new TypedDegrade($this, $profile, $this->inline->plain, $this->o->xhtml ? "<br />\n" : "<br>\n");
    }

    /**
     * @param array<\MarkupCarve\Carve\Ast\BlockContent> $nodes
     * @param int $depth
     *
     * @return array<string>
     */
    public function blocks(array $nodes, int $depth): array
    {
        $out = [];
        foreach ($nodes as $node) {
            if ($this->includesExpanded && $node instanceof IncludeNode && $node->children !== null) {
                $this->expandedInclude();
                array_push($out, ...$this->blocks($node->children, $depth));

                continue;
            }
            $html = $this->block($node, $depth);
            if ($html !== null) {
                $out[] = $html;
            }
        }

        return $out;
    }

    public function block(BlockContent $node, int $depth): ?string
    {
        if ($this->degrade !== null && $this->inline->profile?->degrades($node) === true) {
            return $this->degrade->block($node, $depth);
        }

        return match (true) {
            $node instanceof Paragraph => $node->caption === null
                ? $this->paragraphBlock($node, $depth) : $this->figures->captioned($node, $depth),
            $node instanceof Heading => $this->heading($node, $depth, false),
            $node instanceof ListNode => $this->list($node, $depth),
            $node instanceof CodeBlock => $node->caption === null
                ? $this->codeBlock($node, $depth) : $this->figures->captioned($node, $depth),
            $node instanceof BlockQuote => $node->caption === null ? $this->quote($node, $depth) : $this->figures->captioned($node, $depth),
            $node instanceof Table => $this->tables->table($node, $depth),
            $node instanceof ThematicBreak => $this->thematicBreak($node, $depth),
            default => $this->rareBlock($node, $depth),
        };
    }

    /**
     * The block kinds ordinary prose seldom holds, checked after the common ones.
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    private function rareBlock(BlockContent $node, int $depth): ?string
    {
        return match (true) {
            $node instanceof DefinitionList => $this->containers->definitionList($node, $depth),
            $node instanceof Div => $this->containers->div($node, $depth),
            $node instanceof Admonition => $this->containers->admonition($node, $depth),
            $node instanceof Directive => $this->containers->directive($node, $depth),
            $node instanceof RawBlock => $this->rawBlock($node, $depth),
            $node instanceof LineBlock => $this->containers->lineBlock($node, $depth),
            $node instanceof FigureGroup => $this->figures->figureGroup($node, $depth),
            $node instanceof IncludeNode => $this->includes->block($node, $depth),
            $node instanceof LinkReferenceDefinition, $node instanceof Comment, $node instanceof Footnote,
            $node instanceof Frontmatter, $node instanceof AbbreviationDef => null,
            $node instanceof SnippetDefinition => $this->snippetDefinition(),
            $node instanceof SnippetUse => $this->inline->snippets?->block($node, $depth) ?? throw new UnsupportedNode(),
            default => throw new UnsupportedNode(),
        };
    }

    /**
     * C2-N-090: a definition writes nothing at its place; under `roundtrip` a run of them is a template the engine
     * writes (C2-H-216).
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    private function snippetDefinition(): null
    {
        if ($this->o->roundtrip) {
            throw new UnsupportedNode();
        }

        return null;
    }

    /**
     * A paragraph at its place among blocks, followed by the long descriptions of the images it wrote (C2-H-080).
     */
    public function paragraphBlock(Paragraph $node, int $depth): ?string
    {
        $from = count($this->inline->longImages);
        $html = $this->paragraph($node, $depth, false);

        return count($this->inline->longImages) === $from
            ? $html : $this->figures->withLongDescriptions($html, array_slice($this->inline->longImages, $from), $depth);
    }

    /**
     * C2-H-018 to C2-H-020: a paragraph of only line breaks writes nothing.
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    public function paragraph(Paragraph $node, int $depth, bool $bare): ?string
    {
        if (!$this->visible($node)) {
            return null;
        }
        $image = $node->role === 'image' ? $this->figures->blockImage($node) : null;
        if ($image !== null) {
            return $this->pad($depth) . $this->figures->imageParagraph($image, $node);
        }
        $content = $this->inline->inlines($node->children);
        if ($content === '' && $this->inline->profile !== null) {
            // C2-H-019: a paragraph a profile has emptied writes nothing, which the engine decides beside its siblings.
            throw new UnsupportedNode();
        }
        if ($node->attrs === null && $node->lang === null && $node->dir === null && ($bare || !$this->lines)) {
            return $bare ? $this->pad($depth) . $content : $this->pad($depth) . '<p>' . $content . '</p>';
        }
        $attrs = $this->attrs($node->attrs, $node->lang, $node->dir, style: ['align' => true], line: $this->line($node->pos));

        return $this->pad($depth) . '<p' . $attrs . '>' . $content . '</p>';
    }

    public function bareReadsBack(Paragraph|IncludeNode $node, ?BlockContent $next = null): bool
    {
        return $this->figures->bareReadsBack($node, $next);
    }

    /**
     * C2-H-019, C2-H-070: a link definition or a comment writes nothing at its place, nor does a paragraph of only
     * comments once the breaks C2-H-069 drops are left out.
     */
    public function visible(BlockContent $node): bool
    {
        if (!$node instanceof Paragraph) {
            return !$node instanceof LinkReferenceDefinition && !$node instanceof Comment && !$node instanceof Footnote
                && !$node instanceof Frontmatter && !$node instanceof AbbreviationDef && !$node instanceof SnippetDefinition;
        }
        $hard = false;
        foreach ($node->children as $kid) {
            if ($kid instanceof HardBreak) {
                $hard = true;
            } elseif (!$kid instanceof Comment && !$kid instanceof SoftBreak) {
                return true;
            }
        }
        if (!$hard) {
            return false;
        }
        foreach ($this->inline->dropCommentLineBreaks($node->children, false) as $kid) {
            if (!$kid instanceof Comment) {
                return true;
            }
        }

        return false;
    }

    private function heading(Heading $node, int $depth, bool $inSection): string
    {
        $level = $this->level($node);
        if ($level > 6) {
            return $this->deepHeading($node, $level, $depth, $inSection);
        }
        $carriers = $this->o->roundtrip ? $this->carriers->heading($node, $level, $inSection) : [];
        if ($node->attrs === null && $node->lang === null && $node->dir === null && !$this->lines && $carriers === []) {
            $id = $inSection ? null : $node->generatedId;
            $open = $id !== null && $id !== ''
                ? '<h' . $level . ' id="' . Escape::attr($this->o->idPrefix . $id) . '">' : '<h' . $level . '>';
        } else {
            // The id argument of AttrWriter::build: an authored empty id is left to the attributes (C2-A-032).
            $id = $node->attrs->id ?? $node->generatedId;
            $id = $inSection ? '' : ($id === '' ? null : $id ?? '');
            $open = '<h' . $level . $this->aw->build(
                $carriers,
                $id,
                $this->inline->attrsOf($node->attrs),
                $node->lang,
                style: ['align' => true],
                sourceLine: $this->line($node->pos),
                dir: $node->dir,
            ) . '>';
        }

        return $this->pad($depth) . $open . $this->inline->inlines($node->children) . '</h' . $level . '>';
    }

    /**
     * C2-H-050, C2-H-053: raw HTML is written as it is under `rawHtml`, and escaped in a code block otherwise. A raw
     * block of another format writes nothing and is reported, which the engine path does.
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    private function rawBlock(RawBlock $node, int $depth): string
    {
        if ($node->format !== 'html') {
            throw new UnsupportedNode();
        }
        if ($this->o->rawHtml) {
            return str_ends_with($node->value, "\n") ? substr($node->value, 0, -1) : $node->value;
        }

        return $this->pad($depth) . '<pre' . $this->attrs($node->attrs, $node->lang, $node->dir, line: $this->line($node->pos))
            . '><code class="language-html">'
            . Escape::text($node->value) . '</code></pre>';
    }

    private function thematicBreak(ThematicBreak $node, int $depth): string
    {
        $attrs = $this->attrs($node->attrs, $node->lang, $node->dir, line: $this->line($node->pos));

        return $this->pad($depth) . '<hr' . $attrs . ($this->o->xhtml ? ' />' : '>');
    }

    /**
     * C2-H-047, C2-H-048.
     */
    private function codeBlock(CodeBlock $node, int $depth): string
    {
        return $this->pad($depth) . $this->code($node, $this->inline->attrsOf($node->attrs));
    }

    /**
     * C2-H-206, C2-H-207: the `<pre>` of a code block, or the trusted HTML the `codeBlockRenderer` gives for it.
     */
    public function code(CodeBlock $node, ?Attrs $attrs): string
    {
        $html = $this->pre($node, $attrs);
        if ($this->o->typedCodeBlockRenderer === null) {
            return $html;
        }
        // The renderer is asked once the whole render has stayed on this path, so a fallback never asks it twice.
        $this->hosted[] = [$node, $html];

        return "\0" . (count($this->hosted) - 1) . "\0";
    }

    /**
     * Asks the `codeBlockRenderer` for each code block in render order and puts its HTML in the block's place.
     *
     * @throws \MarkupCarve\Carve\OptionError
     */
    private function withHostedCode(string $html): string
    {
        $renderer = $this->o->typedCodeBlockRenderer;
        $written = [];
        foreach ($this->hosted as $at => [$node, $default]) {
            $host = $renderer === null ? null : $renderer($node, $default);
            if ($host !== null && !is_string($host)) {
                throw new OptionError('option codeBlockRenderer: returned a value that is neither text nor nothing');
            }
            $written["\0" . $at . "\0"] = $host ?? $default;
        }

        return strtr($html, $written);
    }

    /**
     * The `<pre>` of a code block with `$attrs` for its authored attributes; a title stands in `title` unless one is
     * authored.
     */
    public function pre(CodeBlock $node, ?Attrs $attrs): string
    {
        $structural = [];
        if ($node->title !== null) {
            $this->scanNotes();
        }
        if ($node->title !== null && $attrs?->get('title') === null) {
            $structural[] = ['title', $this->plainOf($node->title)];
        }
        if ($this->o->roundtrip && $node->groupLabel !== null) {
            $structural[] = ['data-carve-label', $node->groupLabel];
        }
        $syntax = $node->syntax;
        $class = $syntax !== null && $syntax !== '' ? ' class="' . Escape::attr('language-' . $syntax) . '"' : '';

        $built = $this->aw->build($structural, null, $attrs, $node->lang, sourceLine: $this->line($node->pos), dir: $node->dir);

        return '<pre' . $built . '><code' . $class . '>'
            . Escape::text($node->value) . '</code></pre>';
    }

    /**
     * C2-H-006, C2-H-041: a quote of one paragraph stands on one line.
     */
    public function quote(BlockQuote $node, int $depth): string
    {
        $open = '<blockquote' . $this->attrs($node->attrs, $node->lang, $node->dir, line: $this->line($node->pos)) . '>';
        $visible = array_values(array_filter($this->expanded($node->children), $this->visible(...)));
        if (count($visible) === 1 && $this->leadParagraph($visible[0])) {
            $p = $this->lead($visible[0], 0, false);
            if ($p !== null) {
                return $this->pad($depth) . $open . $p . '</blockquote>';
            }
        }

        return $this->container($open, '</blockquote>', $this->blocks($node->children, $depth + 1), $depth);
    }

    /**
     * C2-H-029 to C2-H-031.
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    private function list(ListNode $node, int $depth): string
    {
        $marker = $node->marker;
        $ordered = $marker instanceof ListNodeMarkerOrdered;
        $tight = $node->spacing !== 'loose';
        $items = [];
        $task = false;
        foreach ($node->children as $item) {
            if (!$item instanceof ListItem) {
                throw new UnsupportedNode();
            }
            $task = $task || $item->task !== null;
            $items[] = $this->item($item, $depth + 1, $tight, $ordered);
        }
        $tag = $ordered ? 'ol' : 'ul';
        $structural = $marker instanceof ListNodeMarkerOrdered ? $this->carriers->ordered($marker) : [];
        if ($this->o->roundtrip) {
            array_push($structural, ...$this->carriers->list($node, $tight, count($items)));
        }
        $open = '<' . $tag . ($task
            ? $this->aw->build(
                $structural,
                null,
                $this->inline->attrsOf($node->attrs),
                $node->lang,
                ['task-list'],
                sourceLine: $this->line($node->pos),
                dir: $node->dir,
            )
            : $this->attrs($node->attrs, $node->lang, $node->dir, $structural, line: $this->line($node->pos))) . '>';
        if ($items === []) {
            return $this->pad($depth) . $open . "\n" . $this->pad($depth) . '</' . $tag . '>';
        }

        return $this->container($open, '</' . $tag . '>', $items, $depth);
    }

    /**
     * C2-H-007, C2-H-034, C2-H-035: the lead paragraph of a tight item is written bare on the `<li>` line.
     */
    private function item(ListItem $item, int $depth, bool $tight, bool $ordered): string
    {
        $open = $item->task === null
            ? $this->pad($depth) . '<li' . $this->attrs($item->attrs, $item->lang, $item->dir, line: $this->line($item->pos)) . '>'
            : $this->pad($depth) . $this->tasks->open($item, $item->task->mark, $ordered);
        $rest = array_values(array_filter($this->expanded($item->children), $this->visible(...)));
        if ($rest === []) {
            return $open . '</li>';
        }
        $first = '';
        $lead = $rest[0];
        $leads = $lead instanceof Paragraph ? $this->writesParagraph($lead) : $this->leadParagraph($lead);
        if ($leads && ($lead instanceof Paragraph || $lead instanceof IncludeNode)) {
            $first = (string)$this->lead($lead, 0, $tight && $this->figures->bareReadsBack($lead, $rest[1] ?? null));
            $rest = array_slice($rest, 1);
            if ($rest === []) {
                return $open . $first . '</li>';
            }
        }
        $lines = [];
        foreach ($rest as $child) {
            $html = match (true) {
                $child instanceof Paragraph && $child->caption === null => $this->paragraph($child, $depth + 1, false),
                $child instanceof IncludeNode && $child->children === null && $child->caption === null
                    => $this->includes->unexpanded($child, $depth + 1, false),
                default => $this->block($child, $depth + 1),
            };
            if ($html !== null) {
                $lines[] = $html;
            }
        }
        if ($lines === []) {
            return $open . $first . "\n" . $this->pad($depth) . '</li>';
        }

        return $open . $first . "\n" . implode("\n", $lines) . "\n" . $this->pad($depth) . '</li>';
    }

    /**
     * A paragraph written as the lead of its container: no caption, and not a block image, which stands on its own line.
     *
     * @phpstan-assert-if-true \MarkupCarve\Carve\Ast\Generated\Paragraph|\MarkupCarve\Carve\Ast\Generated\IncludeNode $node
     */
    public function leadParagraph(BlockContent $node): bool
    {
        return $this->paragraphLike($node) && !($node instanceof Paragraph && !$this->writesParagraph($node));
    }

    /**
     * C2-H-091: an uncaptioned paragraph that is not a block image is written as `<p>`.
     */
    public function writesParagraph(Paragraph $node): bool
    {
        return $node->caption === null && ($node->role !== 'image' || $this->figures->blockImage($node) === null);
    }

    /**
     * C2-H-133: an uncaptioned paragraph, or an unexpanded include without a caption, which is laid out as one.
     *
     * @phpstan-assert-if-true \MarkupCarve\Carve\Ast\Generated\Paragraph|\MarkupCarve\Carve\Ast\Generated\IncludeNode $node
     */
    public function paragraphLike(BlockContent $node): bool
    {
        return ($node instanceof Paragraph || ($node instanceof IncludeNode && $node->children === null)) && $node->caption === null;
    }

    /**
     * A block `leadParagraph()` accepts, written as a paragraph.
     */
    public function lead(Paragraph|IncludeNode $node, int $depth, bool $bare): ?string
    {
        return $node instanceof Paragraph ? $this->paragraph($node, $depth, $bare) : $this->includes->unexpanded($node, $depth, $bare);
    }

    /**
     * Numbers the notes of the whole document now: marks in text written as plain text (a title, an include caption)
     * still number their notes (RenderState scans the whole tree).
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    public function scanNotes(): void
    {
        $this->inline->notes ??= new TypedNotes($this->inline->document ?? throw new UnsupportedNode());
    }

    /**
     * Blocks with each expanded include replaced by its blocks, at any depth (HtmlRenderer::documentBlocks()).
     *
     * @param array<\MarkupCarve\Carve\Ast\BlockContent> $nodes
     *
     * @return array<\MarkupCarve\Carve\Ast\BlockContent>
     */
    public function expanded(array $nodes): array
    {
        if (!$this->includesExpanded) {
            return $nodes;
        }
        foreach ($nodes as $node) {
            if ($node instanceof IncludeNode && $node->children !== null) {
                return $this->includes->flatten($nodes);
            }
        }

        return $nodes;
    }

    /**
     * The level a heading is written at: its own plus the `headingShift` of the options.
     */
    public function level(Heading $node): int
    {
        return max(1, $node->level + $this->o->headingShift);
    }

    /**
     * C2-H-021: a heading above level 6 is a `div` with the heading role and its level. When losses count, the shift
     * that raised it is the engine path's to report.
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    private function deepHeading(Heading $node, int $level, int $depth, bool $inSection): string
    {
        if ($this->strict && $this->o->headingShift !== 0) {
            throw new UnsupportedNode();
        }
        $id = $node->attrs->id ?? $node->generatedId;
        $id = $inSection ? '' : ($id === '' ? null : $id ?? '');
        $attrs = $this->aw->build(
            $this->carriers->deepHeading($node, $level, $inSection),
            $id,
            $this->inline->attrsOf($node->attrs),
            $node->lang,
            style: ['align' => true],
            sourceLine: $this->line($node->pos),
            dir: $node->dir,
        );

        return $this->pad($depth) . '<div' . $attrs . '>' . $this->inline->inlines($node->children) . '</div>';
    }

    /**
     * Whether a loss sends the render to the engine path.
     */
    public function strict(): bool
    {
        return $this->strict;
    }

    /**
     * C2-H-215: under `roundtrip` an expanded include is reported, as it reads back as its blocks; when losses count
     * that is the engine path's to do.
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    public function expandedInclude(): void
    {
        if ($this->o->roundtrip && $this->strict) {
            throw new UnsupportedNode();
        }
    }

    public function table(Table $table, int $depth): string
    {
        return $this->tables->table($table, $depth);
    }

    /**
     * @param array<\MarkupCarve\Carve\Ast\InlineContent> $nodes
     */
    public function plainOf(array $nodes): string
    {
        $this->glyphs ??= new TypedPlainText(false, $this->o->smartTypography ? $this->o->quotes : null);

        return $this->glyphs->of($nodes);
    }
}
