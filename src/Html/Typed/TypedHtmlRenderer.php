<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use MarkupCarve\Carve\Ast\BlockContent;
use MarkupCarve\Carve\Ast\Enum\Dir;
use MarkupCarve\Carve\Ast\Enum\ListSpacing;
use MarkupCarve\Carve\Ast\Enum\ParagraphRole;
use MarkupCarve\Carve\Ast\Generated\AbbreviationDef;
use MarkupCarve\Carve\Ast\Generated\Admonition;
use MarkupCarve\Carve\Ast\Generated\BlockExtension;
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
use MarkupCarve\Carve\Ast\Generated\LeafExtension;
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
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node as TypedNode;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Ast\Value\ListNodeMarkerOrdered;
use MarkupCarve\Carve\Ast\Value\Position;
use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Block\OwnLines;
use MarkupCarve\Carve\Extension\ClaimScan;
use MarkupCarve\Carve\Generated\Option\Adapter;
use MarkupCarve\Carve\Generated\Option\RenderProfile;
use MarkupCarve\Carve\Html\AttrWriter;
use MarkupCarve\Carve\Html\Escape;
use MarkupCarve\Carve\Html\HeadingShift;
use MarkupCarve\Carve\Html\RenderLog;
use MarkupCarve\Carve\Options;
use MarkupCarve\Carve\Snippet\Expander;
use WeakMap;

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

    private TypedHeadingIds $headingIds;

    /**
     * The document may hold snippet definitions or uses; their copies can change the generated heading ids.
     */
    private bool $snippetDefinitions = true;

    /**
     * The paragraph among the document's own blocks being written, which writes nothing once a profile empties it.
     */
    public ?Paragraph $documentParagraph = null;

    private AttrWriter $aw;

    private RenderLog $log;

    private bool $used = false;

    private bool $includesExpanded = true;

    /**
     * `sourceLines` is set and the document kept its positions.
     */
    private bool $lines = false;

    private ?OwnLines $ownLines = null;

    /**
     * Every loss sends the render to the engine path: under `strictLosses`, or for a caller that reports losses.
     */
    private bool $strict = false;

    private TypedResolution $resolution;

    /**
     * The cross-reference targets of each tree whose fragments this renderer writes.
     *
     * @var \WeakMap<\MarkupCarve\Carve\Ast\Generated\Document, \MarkupCarve\Carve\Html\Typed\TypedXrefs>
     */
    private WeakMap $targets;

    private TypedCodeBlocks $codeBlocks;

    private ?TypedPlainText $glyphs = null;

    /**
     * Set under a profile other than `full`.
     */
    public ?TypedDegrade $degrade = null;

    public readonly TypedTaskLabels $taskLabels;

    /**
     * @param \MarkupCarve\Carve\Options $o
     * @param bool $transformsRun The caller ran the registered document transforms on the view it renders.
     * @param \MarkupCarve\Carve\Ast\Generated\Document|null $shifted The view the heading shift raised before the
     *   transforms changed it (C2-H-208): the rendered view is written at its own levels, and the shift's loss names the
     *   first heading of this view above level 6.
     */
    public function __construct(
        public readonly Options $o,
        private readonly bool $transformsRun = false,
        private readonly ?Document $shifted = null,
    ) {
        $this->resolution = new TypedResolution();
        $this->targets = new WeakMap();
        $this->taskLabels = new TypedTaskLabels();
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
        $this->inline = new TypedInlineRenderer($this->o, $this->aw, $this->log, $this->resolution);
        $this->figures = new TypedFigures($this, $this->inline, $this->aw);
        $this->inline->extensionRenderer = $this->o->extensions === [] && $this->o->rendered === []
            ? null : new TypedExtensionRenderer($this, $this->inline, $this->aw, $this->log, $this->figures);
        $this->tables = new TypedTableRenderer($this, $this->figures, $this->inline, $this->aw);
        $this->tasks = new TypedTaskItems($this, $this->inline, $this->aw);
        $this->includes = new TypedIncludes($this);
        $this->containers = new TypedContainers($this, $this->inline, $this->aw);
        $this->headingIds = new TypedHeadingIds();
        $this->inline->headingIds = $this->headingIds;
        $this->carriers = new TypedCarriers($this->o, $this->aw, $this->headingIds);
    }

    /**
     * The HTML of `$doc`, or null when a node or an option needs the engine renderer, or when a loss occurs while
     * losses are reported. `$doc` must be resolved with the heading ids of the options (an unchanged `parse()` result);
     * nothing here resolves it again.
     *
     * @param \MarkupCarve\Carve\Ast\Generated\Document $doc
     * @param bool $includes The document may hold expanded includes; a typed parse never does.
     * @param bool $lossless Give up on any loss, as under `strictLosses`, so the caller can report none.
     * @param \MarkupCarve\Carve\Block\OwnLines|null $ownLines The own lines of the captioned blocks of a source render.
     * @param bool $snippets False when the parse saw no snippet definition or use.
     * @param \MarkupCarve\Carve\Html\Typed\TypedResolution|null $resolution The results of a view a document
     *   transform changed, in place of those the parse wrote into the nodes.
     * @param \MarkupCarve\Carve\Ast\Generated\Document|null $targets The tree `$doc` is a fragment of: its
     *   cross-reference targets (C2-H-219).
     */
    public function render(
        Document $doc,
        bool $includes = true,
        bool $lossless = false,
        ?OwnLines $ownLines = null,
        bool $snippets = true,
        ?TypedResolution $resolution = null,
        ?Document $targets = null,
    ): ?string {
        $out = $this->renderLogged($doc, $includes, $lossless, $ownLines, $snippets, $resolution, $targets);

        return $out === null || ($this->strict && $out->losses !== []) ? null : $out->html;
    }

    /**
     * The HTML of `$doc` with the render losses it logged, or null when a node or an option needs the engine
     * renderer. With `$lossless` a loss the readonly nodes cannot place sends the render to the engine path.
     *
     * @param \MarkupCarve\Carve\Ast\Generated\Document $doc
     * @param bool $includes The document may hold expanded includes; a typed parse never does.
     * @param bool $lossless Losses are reported, so each one must name its node.
     * @param \MarkupCarve\Carve\Block\OwnLines|null $ownLines The own lines of the captioned blocks of a source render.
     * @param bool $snippets False when the parse saw no snippet definition or use.
     * @param \MarkupCarve\Carve\Html\Typed\TypedResolution|null $resolution The results of a changed view.
     * @param \MarkupCarve\Carve\Ast\Generated\Document|null $targets The tree `$doc` is a fragment of.
     */
    public function renderLogged(
        Document $doc,
        bool $includes = true,
        bool $lossless = false,
        ?OwnLines $ownLines = null,
        bool $snippets = true,
        ?TypedResolution $resolution = null,
        ?Document $targets = null,
    ): ?TypedRendered {
        if (!$this->supports()) {
            return null;
        }
        $resolution ??= new TypedResolution();
        if ($this->used || $resolution->changed()) {
            $this->resolution = $resolution;
            $this->start();
        }
        $this->used = true;
        $this->inline->targets = $targets === null ? null : $this->targets[$targets] ??= $this->inline->xrefsOf($targets);
        $this->includesExpanded = $includes;
        $this->inline->spans->oneScope = !$includes;
        $this->snippetDefinitions = $snippets;
        $this->inline->snippetNodes = $snippets;
        $this->lines = $this->o->sourceLines;
        $this->ownLines = $ownLines;
        $this->strict = $lossless || $this->o->strictLosses;
        $this->log->tracking = $this->strict;
        $gc = gc_enabled();
        gc_disable();
        try {
            $this->codeBlocks = new TypedCodeBlocks($this, $this->aw);
            $html = $this->document($doc);
            $this->shiftLoss($doc);
            $losses = $this->log->losses();

            return new TypedRendered($this->codeBlocks->withHostedCode($html), $losses);
        } catch (UnsupportedNode) {
            return null;
        } finally {
            $this->log->currentTyped = null;
            if ($gc) {
                gc_enable();
            }
        }
    }

    /**
     * C2-H-208: the first heading the shift raises above level 6 is reported once, after the document.
     */
    private function shiftLoss(Document $doc): void
    {
        $shift = $this->o->headingShift;
        if ($shift <= 0 || !$this->log->tracking) {
            return;
        }
        $raised = $this->shifted === null ? $shift : 0;
        foreach ((new NodeWalker($this->shifted ?? $doc))->filter(Heading::class) as $heading) {
            if ($heading instanceof Heading && $heading->level + $raised > 6) {
                $this->log->loss(HeadingShift::CODE, 'warning', ['shift' => $shift], $heading->pos?->file, at: $heading);
                $this->log->lastMessage('The heading shift of ' . $shift . ' raises a heading above level 6.');

                return;
            }
        }
    }

    public function supports(): bool
    {
        $o = $this->o;

        // An extension node meets a registration on the engine path; see TypedLeaves and TypedContainers.
        return ($o->extensions === [] ? $o->rendered === [] : (new ClaimScan($o->extensions, $this->transformsRun))->inert())
            && ($o->codeBlockRenderer === null || $o->typedCodeBlockRenderer !== null) && !$o->listTable
            && $o->adapter === Adapter::Generic;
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
     * @param \MarkupCarve\Carve\Ast\Enum\Dir|null $dir
     * @param array<array{0: string, 1: string|null}> $structural
     * @param array{decl?: string, first?: bool, align?: bool} $style
     * @param int|null $line
     *
     * @return string
     */
    public function attrs(
        ?Attributes $attributes,
        ?string $lang,
        ?Dir $dir,
        array $structural = [],
        array $style = [],
        ?int $line = null,
    ): string {
        if ($attributes === null && $lang === null && $dir === null && $structural === [] && !isset($style['decl']) && $line === null) {
            return '';
        }
        $attrs = $this->inline->attrsOf($attributes);

        return $this->aw->build($structural, null, $attrs, $lang, style: $style, sourceLine: $line, dir: $dir?->value);
    }

    /**
     * C2-H-016: the source line a block element carries under `sourceLines`, the first line of its node.
     */
    public function line(?Position $pos): ?int
    {
        return $this->lines ? $pos?->startLine : null;
    }

    /**
     * C2-H-016: the position of the block inside the figure of a captioned block, below its attribute lines in a
     * source render.
     */
    public function ownPosition(?Position $pos): ?Position
    {
        return $this->ownLines?->of($pos) ?? $pos;
    }

    /**
     * No source line is written, or the own lines of the captioned blocks are recorded.
     */
    public function knowsOwnLines(): bool
    {
        return !$this->lines || $this->ownLines !== null;
    }

    /**
     * The document's blocks with the facts of one render: the derived-text budget, the profile and the snippets.
     */
    private function document(Document $doc): string
    {
        $this->inline->document = $doc;
        $this->inline->spans->startBudget(Expander::budgetFor(max(0, $doc->srcByteLength ?? 0)));
        $this->inline->spans->strict = $this->strict;
        $this->useProfile($doc);
        if ($this->o->roundtrip && $this->strict) {
            $this->roundtripIncludes($doc);
        }
        $this->inline->extensionRenderer?->admit($doc);
        $this->inline->snippets = new TypedSnippets($doc, $this, $this->inline, $this->strict);
        if ($this->snippetDefinitions) {
            $this->inline->snippets->reportRefused($this->log);
        }
        $this->inline->plain->useText = $this->inline->snippets->text(...);
        if ($this->resolution->changed()) {
            $this->headingIds->resolvedBy($this->resolution);
            if ($this->snippetDefinitions) {
                $this->inline->snippets->admitHeadings();
            }
        } elseif ($this->snippetDefinitions && !$this->o->parseIds) {
            $this->headingIds->derive($doc, $this->o->headingIds, $this->inline->snippets, $this->inline->plain);
        }

        return (new TypedDocumentWriter($this, $this->inline, $this->aw, $this->carriers, $this->log))->write($doc);
    }

    /**
     * C2-H-165: a profile other than `full` whose degraded nodes this renderer writes as the engine does.
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    private function useProfile(Document $doc): void
    {
        if ($this->o->profile === RenderProfile::Full) {
            return;
        }
        $profile = new TypedProfile($this->o->profile);
        if (!$profile->admits($doc, $this->strict)) {
            throw new UnsupportedNode();
        }
        $this->inline->profile = $profile;
        $this->degrade = new TypedDegrade($this, $profile, $this->inline->plain, $this->o->xhtml ? "<br />\n" : "<br>\n", $this->inline);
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
            if ($node instanceof IncludeNode && $node->children !== null && $this->flattens($node)) {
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
        if (!$this->log->tracking) {
            return $this->blockContent($node, $depth);
        }
        $previous = $this->log->currentTyped;
        $this->log->currentTyped = $node instanceof TypedNode ? $node : null;
        $html = $this->blockContent($node, $depth);
        $this->log->currentTyped = $previous;

        return $html;
    }

    private function blockContent(BlockContent $node, int $depth): ?string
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
            $node instanceof LeafExtension => $this->containers->leafExtension($node, $depth),
            $node instanceof BlockExtension => ($this->inline->extensionRenderer ?? throw new UnsupportedNode())->block($node, $depth),
            $node instanceof FigureGroup => $this->figures->figureGroup($node, $depth),
            $node instanceof IncludeNode => $this->includes->block($node, $depth),
            $node instanceof LinkReferenceDefinition, $node instanceof Comment, $node instanceof Footnote,
            $node instanceof Frontmatter, $node instanceof AbbreviationDef => null,
            $node instanceof SnippetDefinition, $node instanceof SnippetUse => $this->snippet($node, $depth),
            default => throw new UnsupportedNode(),
        };
    }

    /**
     * C2-N-090, C2-H-214: a definition writes nothing at its place, a block use the paragraph of its copy.
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    private function snippet(SnippetDefinition|SnippetUse $node, int $depth): ?string
    {
        $snippets = $this->inline->snippets ?? throw new UnsupportedNode();

        return $node instanceof SnippetUse ? $this->paragraph($snippets->paragraph($node), $depth, false) : $snippets->definition();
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
            if ($this->log->tracking) {
                $this->inline->profile?->reportSilentComments($node, $this->log);
            }

            return null;
        }
        $image = $node->role === ParagraphRole::Image ? $this->figures->blockImage($node) : null;
        if ($image !== null) {
            return $this->pad($depth) . $this->figures->imageParagraph($image, $node);
        }
        $content = ($this->inline->snippetNodes ? $this->inline->snippets?->copyContent($node) : null)
            ?? $this->inline->inlines($node->children);
        if ($content === '' && $this->inline->profile !== null) {
            // C2-H-019: a paragraph a profile has emptied writes nothing, which the engine decides beside its siblings.
            return $node === $this->documentParagraph ? null : throw new UnsupportedNode();
        }
        $carriers = $this->copyCarriers($node);
        if ($node->attrs === null && $node->lang === null && $node->dir === null && $carriers === '' && ($bare || !$this->lines)) {
            return $bare ? $this->pad($depth) . $content : $this->pad($depth) . '<p>' . $content . '</p>';
        }

        return $this->pad($depth) . '<p' . $this->paragraphAttrs($node, $carriers) . '>' . $content . '</p>';
    }

    /**
     * C2-H-215: the roundtrip carriers of a copy paragraph, or ''.
     */
    private function copyCarriers(Paragraph $node): string
    {
        return $this->o->roundtrip && $this->inline->snippetNodes ? $this->inline->snippets?->paragraphCarriers($node) ?? '' : '';
    }

    /**
     * C2-H-016, C2-H-215: the attributes of a paragraph; the source line stands after the snippet carriers too.
     */
    public function paragraphAttrs(Paragraph $node, string $carriers = ''): string
    {
        $line = $this->line($node->pos);
        $attrs = $this->attrs($node->attrs, $node->lang, $node->dir, style: ['align' => true], line: $line);
        $tail = $line === null ? '' : ' data-source-line="' . $line . '"';
        if ($carriers === '' || $tail === '' || !str_ends_with($attrs, $tail)) {
            return $attrs . $carriers;
        }

        return substr($attrs, 0, -strlen($tail)) . $carriers . $tail;
    }

    public function bareReadsBack(Paragraph|IncludeNode $node, ?BlockContent $next = null): bool
    {
        return $this->figures->bareReadsBack($node, $next);
    }

    /**
     * The blocks of a container that write something. Under a profile a degraded block that writes nothing is reported
     * when it is found, ahead of its earlier siblings, so its report is held until a loss of a later node is logged
     * (HtmlRenderer::visibleOf()).
     *
     * @param array<\MarkupCarve\Carve\Ast\BlockContent> $nodes
     *
     * @return array<\MarkupCarve\Carve\Ast\BlockContent>
     */
    public function visibleOf(array $nodes): array
    {
        $out = [];
        $profile = $this->inline->profile;
        foreach ($nodes as $node) {
            if ($this->visible($node)) {
                $out[] = $node;
            } elseif ($this->log->tracking && $profile?->degrades($node) === true) {
                $this->holdSilent($profile, $node);
            } elseif ($this->log->tracking && $profile !== null && $node instanceof Paragraph) {
                $this->holdSilent($profile, $node, true);
            }
        }

        return $out;
    }

    /**
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    private function holdSilent(TypedProfile $profile, BlockContent $node, bool $comments = false): void
    {
        $pos = property_exists($node, 'pos') ? $node->pos : null;
        if (!$pos instanceof Position) {
            throw new UnsupportedNode();
        }
        $count = $this->log->count();
        $this->log->holding = true;
        if ($comments && $node instanceof Paragraph) {
            $profile->reportSilentComments($node, $this->log);
        } else {
            $profile->reportSilent($node, $this->log);
        }
        $this->log->holding = false;
        $this->log->holdTyped($count, $pos);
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

    public function heading(Heading $node, int $depth, bool $inSection): string
    {
        $level = $this->level($node);
        if ($level > 6) {
            return $this->deepHeading($node, $level, $depth, $inSection);
        }
        $carriers = $this->o->roundtrip ? $this->carriers->heading($node, $level, $inSection) : [];
        if ($node->attrs === null && $node->lang === null && $node->dir === null && !$this->lines && $carriers === []) {
            $id = $inSection ? null : $this->headingIds->generated($node);
            $open = $id !== null && $id !== ''
                ? '<h' . $level . ' id="' . Escape::attr($this->o->idPrefix . $id) . '">' : '<h' . $level . '>';
        } else {
            // The id argument of AttrWriter::build: an authored empty id is left to the attributes (C2-A-032).
            $id = $node->attrs->id ?? $this->headingIds->generated($node);
            $id = $inSection ? '' : ($id === '' ? null : $id ?? '');
            $open = '<h' . $level . $this->aw->build(
                $carriers,
                $id,
                $this->inline->attrsOf($node->attrs),
                $node->lang,
                style: ['align' => true],
                sourceLine: $this->line($node->pos),
                dir: $node->dir?->value,
            ) . '>';
        }

        return $this->pad($depth) . $open . $this->inline->inlines($node->children) . '</h' . $level . '>';
    }

    /**
     * C2-H-050, C2-H-053: raw HTML is written as it is under `rawHtml`, and escaped in a code block otherwise. A raw
     * block of another format writes nothing and is reported.
     */
    private function rawBlock(RawBlock $node, int $depth): ?string
    {
        if ($node->format !== 'html') {
            if ($this->log->tracking) {
                $this->log->loss('raw-format-dropped', 'warning', ['kind' => 'block', 'format' => $node->format, 'target' => 'HTML']);
            }

            return null;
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
        return $this->codeBlocks->code($node, $attrs);
    }

    /**
     * C2-H-006, C2-H-041: a quote of one paragraph stands on one line.
     */
    public function quote(BlockQuote $node, int $depth): string
    {
        $open = '<blockquote' . $this->attrs($node->attrs, $node->lang, $node->dir, line: $this->line($node->pos)) . '>';
        $visible = $this->visibleOf($this->expanded($node->children));
        // C2-N-077: a degraded include is reported as degraded, not as an unresolved directive.
        $degraded = count($visible) === 1 && $this->degrade?->degrades($visible[0]) === true;
        if (count($visible) === 1 && !($degraded && $visible[0] instanceof IncludeNode) && $this->leadParagraph($visible[0])) {
            $p = $this->lead($visible[0], 0, false);
            if ($p !== null) {
                return $this->pad($depth) . $open . $p . '</blockquote>';
            }
        }
        if ($degraded) {
            return $this->degrade->quote($open, $visible[0], $depth);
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
        $tight = $node->spacing !== ListSpacing::Loose;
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
                dir: $node->dir?->value,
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
            : $this->pad($depth) . $this->tasks->open($item, $item->task->mark->value, $ordered);
        $rest = $this->visibleOf($this->expanded($item->children));
        if ($rest === []) {
            return $open . '</li>';
        }
        if ($this->degrade?->degradesAny($rest) === true) {
            return $this->degrade->item($open, $rest, $depth, $tight, $item->task === null);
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
        return $node->caption === null && ($node->role !== ParagraphRole::Image || $this->figures->blockImage($node) === null);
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
     */
    public function scanNotes(): void
    {
        $this->inline->notes();
    }

    /**
     * Blocks with each expanded include replaced by its blocks, at any depth (HtmlRenderer::documentBlocks()), and each
     * block snippet use by its paragraph.
     *
     * @param array<\MarkupCarve\Carve\Ast\BlockContent> $nodes
     *
     * @return array<\MarkupCarve\Carve\Ast\BlockContent>
     */
    public function expanded(array $nodes): array
    {
        foreach ($nodes as $node) {
            if ($this->flattens($node)) {
                $nodes = $this->includes->flatten($nodes);

                break;
            }
        }

        return $this->inline->snippetNodes ? $this->inline->snippets?->paragraphs($nodes) ?? $nodes : $nodes;
    }

    /**
     * Whether `$node` is an expanded include whose blocks take its place; C2-H-165: an include the profile does not
     * allow is degraded to its spelling instead.
     */
    public function flattens(object $node): bool
    {
        return $this->includesExpanded && $node instanceof IncludeNode && $node->children !== null
            && $this->inline->profile?->degrades($node) !== true;
    }

    /**
     * The level a heading is written at: its own plus the `headingShift` of the options.
     */
    public function level(Heading $node): int
    {
        return max(1, $node->level + ($this->shifted === null ? $this->o->headingShift : 0));
    }

    /**
     * C2-H-021: a heading above level 6 is a `div` with the heading role and its level.
     */
    private function deepHeading(Heading $node, int $level, int $depth, bool $inSection): string
    {
        $id = $node->attrs->id ?? $this->headingIds->generated($node);
        $id = $inSection ? '' : ($id === '' ? null : $id ?? '');
        $attrs = $this->aw->build(
            $this->carriers->deepHeading($node, $level, $inSection),
            $id,
            $this->inline->attrsOf($node->attrs),
            $node->lang,
            style: ['align' => true],
            sourceLine: $this->line($node->pos),
            dir: $node->dir?->value,
        );

        return $this->pad($depth) . '<div' . $attrs . '>' . $this->inline->inlines($node->children) . '</div>';
    }

    /**
     * Whether a loss sends the render to the engine path.
     */
    public function log(): RenderLog
    {
        return $this->log;
    }

    public function strict(): bool
    {
        return $this->strict;
    }

    /**
     * C2-N-079: under `roundtrip` each expanded include that no expanded include holds is reported, as it reads back as
     * its blocks; the walk follows `HtmlRenderer::roundtripIncludes()`, child lists only.
     */
    private function roundtripIncludes(Document $doc): void
    {
        $stack = $doc->children;
        while ($stack !== []) {
            $node = array_pop($stack);
            // A block the profile degrades writes its text, which holds no include.
            if ($this->inline->profile?->degrades($node) === true) {
                continue;
            }
            if ($node instanceof IncludeNode && $node->children !== null) {
                $this->log->loss(
                    'include-expanded-roundtrip',
                    'warning',
                    ['path' => (new TypedIncludeText())->shownPath($node)],
                    $node->pos?->file,
                    at: $node,
                );

                continue;
            }
            $children = get_object_vars($node)['children'] ?? null;
            foreach (is_array($children) ? $children : [] as $child) {
                if ($child instanceof Node) {
                    $stack[] = $child;
                }
            }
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
