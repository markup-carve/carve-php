<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use MarkupCarve\Carve\Ast\BlockContent;
use MarkupCarve\Carve\Ast\Generated\AbbreviationDef;
use MarkupCarve\Carve\Ast\Generated\Admonition;
use MarkupCarve\Carve\Ast\Generated\BlockQuote;
use MarkupCarve\Carve\Ast\Generated\CodeBlock;
use MarkupCarve\Carve\Ast\Generated\Comment;
use MarkupCarve\Carve\Ast\Generated\DefinitionDescription;
use MarkupCarve\Carve\Ast\Generated\DefinitionList;
use MarkupCarve\Carve\Ast\Generated\DefinitionTerm;
use MarkupCarve\Carve\Ast\Generated\Directive;
use MarkupCarve\Carve\Ast\Generated\Div;
use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Generated\FigureGroup;
use MarkupCarve\Carve\Ast\Generated\Footnote;
use MarkupCarve\Carve\Ast\Generated\Frontmatter;
use MarkupCarve\Carve\Ast\Generated\HardBreak;
use MarkupCarve\Carve\Ast\Generated\Heading;
use MarkupCarve\Carve\Ast\Generated\Image;
use MarkupCarve\Carve\Ast\Generated\Line;
use MarkupCarve\Carve\Ast\Generated\LineBlock;
use MarkupCarve\Carve\Ast\Generated\LinkReferenceDefinition;
use MarkupCarve\Carve\Ast\Generated\ListItem;
use MarkupCarve\Carve\Ast\Generated\ListNode;
use MarkupCarve\Carve\Ast\Generated\Paragraph;
use MarkupCarve\Carve\Ast\Generated\RawBlock;
use MarkupCarve\Carve\Ast\Generated\SoftBreak;
use MarkupCarve\Carve\Ast\Generated\Table;
use MarkupCarve\Carve\Ast\Generated\Text;
use MarkupCarve\Carve\Ast\Generated\ThematicBreak;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Ast\Value\ListNodeMarkerOrdered;
use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Html\AttrWriter;
use MarkupCarve\Carve\Html\Escape;
use MarkupCarve\Carve\Html\RenderLog;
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

    private AttrWriter $aw;

    private RenderLog $log;

    private bool $used = false;

    private ?TypedPlainText $glyphs = null;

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
        $this->aw = new AttrWriter($this->o, $this->log);
        $this->inline = new TypedInlineRenderer($this->o, $this->aw);
        $this->figures = new TypedFigures($this, $this->inline, $this->aw);
        $this->tables = new TypedTableRenderer($this, $this->figures, $this->inline, $this->aw);
        $this->tasks = new TypedTaskItems($this, $this->inline, $this->aw);
    }

    /**
     * The HTML of `$doc`, or null when a node or an option needs the engine renderer. `$doc` must be resolved with
     * the heading ids of the options (an unchanged `parse()` result); nothing here resolves it again.
     */
    public function render(Document $doc): ?string
    {
        if (!$this->supports()) {
            return null;
        }
        if ($this->used) {
            $this->start();
        }
        $this->used = true;
        $gc = gc_enabled();
        gc_disable();
        try {
            $html = $this->document($doc);

            // A loss under `strictLosses` is the engine path's to report and to count against `allowLosses`.
            return $this->o->strictLosses && $this->log->count() > 0 ? null : $html;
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

        return $o->profile === 'full' && !$o->roundtrip && !$o->sourceLines && $o->extensions === [] && $o->rendered === []
            && $o->headingShift === 0 && $o->codeBlockRenderer === null && !$o->listTable && $o->mode === 'interactive'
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
     *
     * @return string
     */
    public function attrs(?Attributes $attributes, ?string $lang, ?string $dir, array $structural = [], array $style = []): string
    {
        if ($attributes === null && $lang === null && $dir === null && $structural === [] && !isset($style['decl'])) {
            return '';
        }

        return $this->aw->build($structural, null, $this->inline->attrsOf($attributes), $lang, style: $style, dir: $dir);
    }

    /**
     * C2-H-001, C2-H-026, C2-H-027: under `sections` a heading opens a section that ends at the next heading of its
     * level or above.
     */
    private function document(Document $doc): string
    {
        $this->inline->document = $doc;
        $this->inline->spans->derivedRemaining = Expander::budgetFor(max(0, $doc->srcByteLength ?? 0));
        $definitions = false;
        foreach ($doc->children as $child) {
            if ($child instanceof LinkReferenceDefinition) {
                $this->inline->linkDefs[$child->key] ??= $child;
            }
            $definitions = $definitions || $child instanceof Footnote;
        }
        $out = [];
        $open = [];
        foreach ($doc->children as $child) {
            if ($this->o->sections && $child instanceof Heading) {
                while ($open !== [] && end($open) >= $child->level) {
                    array_pop($open);
                    $out[] = $this->pad(count($open)) . '</section>';
                }
                $out[] = $this->pad(count($open)) . '<section' . $this->sectionId($child->attrs->id ?? $child->generatedId) . '>';
                $open[] = $child->level;
                $out[] = $this->heading($child, count($open), true);

                continue;
            }
            $html = $this->block($child, count($open));
            if ($html !== null) {
                $out[] = $html;
            }
        }
        while ($open !== []) {
            array_pop($open);
            $out[] = $this->pad(count($open)) . '</section>';
        }
        // A mark inside a definition no mark reaches still numbers its note (RenderState scans the whole tree).
        if ($this->inline->notes === null && $definitions) {
            $this->inline->notes = new TypedNotes($doc);
        }
        if ($this->inline->notes !== null && $this->inline->notes->notes !== []) {
            $out[] = (new TypedNoteRenderer($this, $this->inline, $this->aw))->section($this->inline->notes);
        }

        return implode("\n", $out);
    }

    /**
     * What AttrWriter::build writes for a section with only the id of its heading.
     */
    private function sectionId(?string $id): string
    {
        if ($id === null) {
            return '';
        }
        if ($id === '') {
            return ' id="' . Escape::attr($this->o->idPrefix) . '"';
        }

        return ' id="' . Escape::attr($this->o->idPrefix === '' ? $id : $this->o->idPrefix . $id) . '"';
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
            $html = $this->block($node, $depth);
            if ($html !== null) {
                $out[] = $html;
            }
        }

        return $out;
    }

    public function block(BlockContent $node, int $depth): ?string
    {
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
            $node instanceof DefinitionList => $this->definitionList($node, $depth),
            $node instanceof Div => $this->div($node, $depth),
            $node instanceof Admonition => $this->admonition($node, $depth),
            $node instanceof Directive => $this->directive($node, $depth),
            $node instanceof RawBlock => $this->rawBlock($node, $depth),
            $node instanceof LineBlock => $this->lineBlock($node, $depth),
            $node instanceof FigureGroup => $this->figures->figureGroup($node, $depth),
            $node instanceof LinkReferenceDefinition, $node instanceof Comment, $node instanceof Footnote,
            $node instanceof Frontmatter, $node instanceof AbbreviationDef => null,
            default => throw new UnsupportedNode(),
        };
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
        if ($node->attrs === null && $node->lang === null && $node->dir === null) {
            return $bare ? $this->pad($depth) . $content : $this->pad($depth) . '<p>' . $content . '</p>';
        }

        return $this->pad($depth) . '<p' . $this->attrs($node->attrs, $node->lang, $node->dir, style: ['align' => true]) . '>'
            . $content . '</p>';
    }

    /**
     * C2-H-018, C2-M-092: a paragraph of only images keeps its `<p>` where the bare form would split into image
     * paragraphs on import (C2-M-013). Block images, which would join a bare run (C2-M-012), take the engine path.
     */
    private function bareReadsBack(Paragraph $node, ?BlockContent $next = null): bool
    {
        if ($next instanceof Paragraph && $next->caption === null && $next->role === 'image' && $this->figures->blockImage($next)) {
            return false;
        }
        $image = false;
        foreach ($node->children as $kid) {
            if ($kid instanceof Image) {
                $image = true;
            } elseif (
                !$kid instanceof SoftBreak && !$kid instanceof Comment && !($kid instanceof Text && trim($kid->value, " \t\n") === '')
            ) {
                return true;
            }
        }
        if (!$image) {
            return true;
        }

        return preg_match('/^(?:\s|<img\b[^>]*>|<!--.*?-->)*$/s', $this->inline->inlines($node->children)) !== 1;
    }

    /**
     * C2-H-019, C2-H-070: a link definition or a comment writes nothing at its place, nor does a paragraph of only
     * comments once the breaks C2-H-069 drops are left out.
     */
    public function visible(BlockContent $node): bool
    {
        if (!$node instanceof Paragraph) {
            return !$node instanceof LinkReferenceDefinition && !$node instanceof Comment && !$node instanceof Footnote
                && !$node instanceof Frontmatter && !$node instanceof AbbreviationDef;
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
        $level = $node->level;
        if ($level > 6) {
            throw new UnsupportedNode();
        }
        if ($node->attrs === null && $node->lang === null && $node->dir === null) {
            $id = $inSection ? null : $node->generatedId;
            $open = $id !== null && $id !== ''
                ? '<h' . $level . ' id="' . Escape::attr($this->o->idPrefix . $id) . '">' : '<h' . $level . '>';
        } else {
            // The id argument of AttrWriter::build: an authored empty id is left to the attributes (C2-A-032).
            $id = $node->attrs->id ?? $node->generatedId;
            $id = $inSection ? '' : ($id === '' ? null : $id ?? '');
            $open = '<h' . $level . $this->aw->build(
                [],
                $id,
                $this->inline->attrsOf($node->attrs),
                $node->lang,
                style: ['align' => true],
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

        return $this->pad($depth) . '<pre' . $this->attrs($node->attrs, $node->lang, $node->dir) . '><code class="language-html">'
            . Escape::text($node->value) . '</code></pre>';
    }

    private function thematicBreak(ThematicBreak $node, int $depth): string
    {
        return $this->pad($depth) . '<hr' . $this->attrs($node->attrs, $node->lang, $node->dir) . ($this->o->xhtml ? ' />' : '>');
    }

    /**
     * C2-H-047, C2-H-048.
     */
    private function codeBlock(CodeBlock $node, int $depth): string
    {
        return $this->pad($depth) . $this->pre($node, $this->inline->attrsOf($node->attrs));
    }

    /**
     * The `<pre>` of a code block with `$attrs` for its authored attributes; a title stands in `title` unless one is
     * authored.
     */
    public function pre(CodeBlock $node, ?Attrs $attrs): string
    {
        $structural = [];
        if ($node->title !== null && $attrs?->get('title') === null) {
            $structural[] = ['title', $this->plainOf($node->title)];
        }
        $syntax = $node->syntax;
        $class = $syntax !== null && $syntax !== '' ? ' class="' . Escape::attr('language-' . $syntax) . '"' : '';

        return '<pre' . $this->aw->build($structural, null, $attrs, $node->lang, dir: $node->dir) . '><code' . $class . '>'
            . Escape::text($node->value) . '</code></pre>';
    }

    /**
     * C2-H-006, C2-H-041: a quote of one paragraph stands on one line.
     */
    public function quote(BlockQuote $node, int $depth): string
    {
        $open = '<blockquote' . $this->attrs($node->attrs, $node->lang, $node->dir) . '>';
        $visible = array_values(array_filter($node->children, $this->visible(...)));
        if (count($visible) === 1 && $this->leadParagraph($visible[0])) {
            $p = $this->paragraph($visible[0], 0, false);
            if ($p !== null) {
                return $this->pad($depth) . $open . $p . '</blockquote>';
            }
        }

        return $this->container($open, '</blockquote>', $this->blocks($node->children, $depth + 1), $depth);
    }

    /**
     * C2-H-042, C2-H-154: the title and label paragraphs of a div, an admonition or a directive.
     *
     * @param array<\MarkupCarve\Carve\Ast\InlineContent>|null $title
     * @param int $depth
     * @param string|null $titleId
     * @param string|null $label
     *
     * @return array<string>
     */
    private function titleAndLabel(?array $title, ?string $label, int $depth, ?string $titleId = null): array
    {
        $out = [];
        if ($title !== null) {
            $id = $titleId === null ? '' : ' id="' . Escape::attr($this->o->idPrefix . $titleId) . '"';
            $out[] = $this->pad($depth) . '<p class="admonition-title"' . $id . '>' . $this->inline->inlines($title) . '</p>';
        }
        if ($label !== null) {
            $out[] = $this->pad($depth) . '<p class="div-label">' . Escape::text($label) . '</p>';
        }

        return $out;
    }

    private function div(Div $node, int $depth): string
    {
        $children = array_merge(
            $this->titleAndLabel($node->title, $node->groupLabel, $depth + 1),
            $this->blocks($node->children, $depth + 1),
        );
        $attrs = $this->attrs($node->attrs, $node->lang, $node->dir, style: ['align' => true]);

        return $this->container('<div' . $attrs . '>', '</div>', $children, $depth);
    }

    /**
     * C2-H-158: a directive that places nothing is a div of its kind; the `footnotes` directive takes the engine path.
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    private function directive(Directive $node, int $depth): string
    {
        if ($node->kind === 'footnotes') {
            throw new UnsupportedNode();
        }
        $children = array_merge(
            $this->titleAndLabel($node->title, $node->groupLabel, $depth + 1),
            $this->blocks($node->children, $depth + 1),
        );
        $attrs = $this->aw->build(
            [],
            null,
            $this->inline->attrsOf($node->attrs),
            $node->lang,
            [$node->kind],
            style: ['align' => true],
            dir: $node->dir,
        );

        return $this->container('<div' . $attrs . '>', '</div>', $children, $depth);
    }

    /**
     * C2-H-154 to C2-H-156: an admonition is labeled by its kind; a titled one needs a generated id, which takes the
     * engine path.
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    private function admonition(Admonition $node, int $depth): string
    {
        $titleId = null;
        $generated = [];
        $attrs = $this->inline->attrsOf($node->attrs);
        if ($attrs === null || ($attrs->get('aria-label') === null && $attrs->get('aria-labelledby') === null)) {
            if ($node->title !== null) {
                $this->inline->notes ??= new TypedNotes($this->inline->document ?? throw new UnsupportedNode());
                $titleId = $this->inline->notes->titleId($node) ?? throw new UnsupportedNode();
            }
            $generated[] = $titleId !== null
                ? ['aria-labelledby', $titleId]
                : ['aria-label', $this->o->label('admonition' . ucfirst($node->kind))];
        }
        $children = array_merge(
            $this->titleAndLabel($node->title, $node->groupLabel, $depth + 1, $titleId),
            $this->blocks($node->children, $depth + 1),
        );
        $kinds = ['admonition', $node->kind];
        $open = '<aside' . $this->aw->build([], null, $attrs, $node->lang, $kinds, [], $generated, dir: $node->dir) . '>';

        return $this->container($open, '</aside>', $children, $depth);
    }

    /**
     * C2-H-043, C2-H-136: stanzas of lines, an empty line between them; a line that ends in a hard break does not
     * repeat the break between lines.
     */
    private function lineBlock(LineBlock $node, int $depth): string
    {
        $break = $this->o->xhtml ? "<br />\n" : "<br>\n";
        $stanzas = [];
        $lines = [];
        $previous = null;
        foreach ($node->children as $line) {
            if (!$line instanceof Line) {
                continue;
            }
            if ($line->children === []) {
                if ($lines !== []) {
                    $stanzas[] = $lines;
                }
                $lines = [];
                $previous = null;

                continue;
            }
            if ($previous !== null && $lines !== [] && $previous->children[count($previous->children) - 1] instanceof HardBreak) {
                $last = count($lines) - 1;
                if (str_ends_with($lines[$last], $break)) {
                    $lines[$last] = substr($lines[$last], 0, -strlen($break));
                }
            }
            $lines[] = $this->inline->verseLine($line->children);
            $previous = $line;
        }
        if ($lines !== []) {
            $stanzas[] = $lines;
        }
        $children = [];
        foreach ($stanzas as $stanza) {
            $children[] = $this->pad($depth + 1) . '<p>' . implode($break, $stanza) . '</p>';
        }
        $open = '<div' . $this->aw->build(
            [],
            null,
            $this->inline->attrsOf($node->attrs),
            $node->lang,
            [],
            ['line-block'],
            style: ['align' => true],
            dir: $node->dir,
        ) . '>';

        return $this->container($open, '</div>', $children, $depth);
    }

    /**
     * C2-H-038 to C2-H-040.
     */
    private function definitionList(DefinitionList $node, int $depth): string
    {
        $lines = [];
        $pad = $this->pad($depth + 1);
        foreach ($node->children as $child) {
            if ($child instanceof DefinitionTerm) {
                $lines[] = $pad . '<dt' . $this->attrs($child->attrs, $child->lang, $child->dir) . '>'
                    . $this->inline->inlines($child->children) . '</dt>';
            } elseif ($child instanceof DefinitionDescription) {
                $lines[] = $this->description($child, $depth + 1);
            }
        }

        return $this->container('<dl' . $this->attrs($node->attrs, $node->lang, $node->dir) . '>', '</dl>', $lines, $depth);
    }

    /**
     * C2-H-039: a description of one paragraph stands on one line, bare.
     */
    private function description(DefinitionDescription $node, int $depth): string
    {
        $open = '<dd' . $this->attrs($node->attrs, $node->lang, $node->dir) . '>';
        $visible = array_values(array_filter($node->children, $this->visible(...)));
        if ($visible === []) {
            return $this->pad($depth) . $open . '</dd>';
        }
        if (count($visible) === 1 && $this->leadParagraph($visible[0])) {
            return $this->pad($depth) . $open . $this->paragraph($visible[0], 0, $this->bareReadsBack($visible[0])) . '</dd>';
        }

        return $this->container($open, '</dd>', $this->blocks($node->children, $depth + 1), $depth);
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
        $structural = $marker instanceof ListNodeMarkerOrdered ? $this->orderedAttributes($marker) : [];
        $open = '<' . $tag . ($task
            ? $this->aw->build($structural, null, $this->inline->attrsOf($node->attrs), $node->lang, ['task-list'], dir: $node->dir)
            : $this->attrs($node->attrs, $node->lang, $node->dir, $structural)) . '>';
        if ($items === []) {
            return $this->pad($depth) . $open . "\n" . $this->pad($depth) . '</' . $tag . '>';
        }

        return $this->container($open, '</' . $tag . '>', $items, $depth);
    }

    /**
     * C2-H-030, C2-H-031: `type`, `start` and `data-delim` of an ordered list.
     *
     * @return array<array{0: string, 1: string}>
     */
    private function orderedAttributes(ListNodeMarkerOrdered $marker): array
    {
        $structural = [];
        $type = Tables::ORDERED_HTML_TYPE[$marker->style] ?? null;
        if ($type !== null) {
            $structural[] = ['type', $type];
        }
        $start = $marker->start ?? 1;
        if ($start !== 1) {
            $structural[] = ['start', (string)$start];
        }
        $delim = Tables::ORDERED_DATA_DELIM[$marker->delimiter] ?? null;
        if ($delim !== null) {
            $structural[] = ['data-delim', $delim];
        }

        return $structural;
    }

    /**
     * C2-H-007, C2-H-034, C2-H-035: the lead paragraph of a tight item is written bare on the `<li>` line.
     */
    private function item(ListItem $item, int $depth, bool $tight, bool $ordered): string
    {
        $open = $item->task === null
            ? $this->pad($depth) . '<li' . $this->attrs($item->attrs, $item->lang, $item->dir) . '>'
            : $this->pad($depth) . $this->tasks->open($item, $item->task->mark, $ordered);
        $rest = array_values(array_filter($item->children, $this->visible(...)));
        if ($rest === []) {
            return $open . '</li>';
        }
        $first = '';
        $lead = $rest[0];
        if ($this->leadParagraph($lead)) {
            $first = (string)$this->paragraph($lead, 0, $tight && $this->bareReadsBack($lead, $rest[1] ?? null));
            $rest = array_slice($rest, 1);
            if ($rest === []) {
                return $open . $first . '</li>';
            }
        }
        $lines = [];
        foreach ($rest as $child) {
            $html = $child instanceof Paragraph && $child->caption === null
                ? $this->paragraph($child, $depth + 1, false) : $this->block($child, $depth + 1);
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
     * @phpstan-assert-if-true \MarkupCarve\Carve\Ast\Generated\Paragraph $node
     */
    public function leadParagraph(BlockContent $node): bool
    {
        return $node instanceof Paragraph && $node->caption === null
            && ($node->role !== 'image' || $this->figures->blockImage($node) === null);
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
