<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use MarkupCarve\Carve\Ast\Attributed;
use MarkupCarve\Carve\Ast\Enum\RefForm;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Abbreviation;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\BlockQuote;
use MarkupCarve\Carve\Ast\Node\Caption;
use MarkupCarve\Carve\Ast\Node\CaptionNumber;
use MarkupCarve\Carve\Ast\Node\CodeBlock;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\FigureGroup;
use MarkupCarve\Carve\Ast\Node\Footnote;
use MarkupCarve\Carve\Ast\Node\FootnoteRef;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Node\Image;
use MarkupCarve\Carve\Ast\Node\IncludeNode;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\InlineFootnote;
use MarkupCarve\Carve\Ast\Node\LeafExtension;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\Math;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\SnippetDefinition;
use MarkupCarve\Carve\Ast\Node\SnippetUse;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\Node\Xref;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Block\TypedTableAlignment;
use MarkupCarve\Carve\EngineOptions as Options;
use MarkupCarve\Carve\Inline\Chars;
use MarkupCarve\Carve\Inline\InlineContext;
use MarkupCarve\Carve\Inline\InlineRunner;
use MarkupCarve\Carve\Option\HeadingIds;
use MarkupCarve\Carve\Resolve\PlainText;
use MarkupCarve\Carve\Resolve\ReferenceTargets;
use MarkupCarve\Carve\Resolve\Resolver;
use MarkupCarve\Carve\Resolve\Slug;
use MarkupCarve\Carve\Snippet\Expander;
use MarkupCarve\Carve\Snippet\Syntax;
use WeakMap;

/**
 * The resolve stage (C2-A-133) on a readonly view a document transform changed, as the engine runs it on the
 * transformed view: definitions, footnote numbers, heading ids, caption and equation numbers, then the results of
 * references. Nothing is copied; the results go to a TypedResolution.
 *
 * @internal
 */
final class TypedViewResolver
{
    use TypedChildren;
    use UsesOutsideView;

    /**
     * @var \WeakMap<\MarkupCarve\Carve\Ast\Node, int|string|\MarkupCarve\Carve\Html\Typed\TypedReference>
     */
    private WeakMap $results;

    private TypedResolution $resolution;

    /**
     * C2-B-085: the definitions of the document's blocks.
     */
    private TypedViewScope $top;

    /**
     * The scope of the file the walk is in (C2-N-053).
     */
    private TypedViewScope $scope;

    /**
     * The scope of each use, expanded include and footnote definition that stands in an included file.
     *
     * @var \WeakMap<object, \MarkupCarve\Carve\Html\Typed\TypedViewScope>
     */
    private WeakMap $scopes;

    /**
     * Notes in number order: a footnote definition or an inline footnote.
     *
     * @var list<\MarkupCarve\Carve\Ast\Node\Footnote|\MarkupCarve\Carve\Ast\Node\InlineFootnote>
     */
    private array $notes = [];

    /**
     * @var \WeakMap<\MarkupCarve\Carve\Ast\Node\Footnote, int>
     */
    private WeakMap $noteNumbers;

    /**
     * Every node but plain text, to refuse a view that holds one object twice.
     *
     * @var \WeakMap<object, true>
     */
    private WeakMap $seen;

    /**
     * Every node but plain text the walk visits; the results of any other node stay as the tree holds them.
     *
     * @var \WeakMap<object, true>
     */
    private WeakMap $visited;

    /**
     * The headings of each block of the document, in document order.
     *
     * @var \WeakMap<\MarkupCarve\Carve\Ast\BlockContent, list<\MarkupCarve\Carve\Ast\Node\Heading>>
     */
    private WeakMap $headings;

    /**
     * Link, image, cross-reference and abbreviation uses in document order.
     *
     * @var list<\MarkupCarve\Carve\Ast\Node\Link|\MarkupCarve\Carve\Ast\Node\Image|\MarkupCarve\Carve\Ast\Node\Xref|\MarkupCarve\Carve\Ast\Node\Abbreviation>
     */
    private array $uses = [];

    /**
     * Authored ids, then generated heading ids.
     *
     * @var array<string, true>
     */
    private array $taken = [];

    /**
     * @var array<string, int>
     */
    private array $suffix = [];

    /**
     * C2-I-084: the id of the first heading whose folded plain text is the key.
     *
     * @var array<string, string>
     */
    private array $headingKeys = [];

    /**
     * @var array<string, string>
     */
    private array $plainKeys = [];

    /**
     * C2-H-095: the ids a cross-reference resolves against.
     *
     * @var array<string, string>
     */
    private array $xrefIds = [];

    /**
     * @var array<string, int>
     */
    private array $sequence = [];

    private TypedPlainText $plain;

    private TypedPlainText $labels;

    private ?NodeWalker $walker = null;

    // Walks a kind the view refuses through its schema slots, on a whole tree and for an export.
    private ?NodeWalker $slots = null;

    /**
     * C2-H-062: a claimed fence's caption belongs to its extension node, whether or not a renderer is registered.
     */
    private TypedExtensionView $fences;

    /**
     * C2-N-090: the first definition of each name, for the plain text of a use's copy.
     *
     * @var array<string, \MarkupCarve\Carve\Ast\Node\SnippetDefinition>
     */
    private array $snippets = [];

    /**
     * The definitions whose copy text is being read, by object id (C2-N-093).
     *
     * @var array<int, true>
     */
    private array $copying = [];

    /**
     * Inside a definition: its nodes are written only through copies, which carry no authored id (C2-N-092).
     */
    private bool $inDefinition = false;

    /**
     * The node count and the text bytes of each definition's content, by object id.
     *
     * @var array<int, array{0: int, 1: int}>
     */
    private array $copySizes = [];

    /**
     * The nodes and the cost the copy text of uses has read so far, bounded like the copies (C2-N-094).
     */
    private int $copyNodes = 0;

    private int $copyCost = 0;

    private int $copyBudget = 0;

    /**
     * @param \MarkupCarve\Carve\EngineOptions $o
     * @param bool $wholeTree Resolve a tree no renderer reads, such as an importer's probe: a kind the readonly
     *   renderer does not write is walked through its schema slots instead of refused, and the render's own checks
     *   are skipped.
     * @param bool $expandUses A snippet use in a heading reads as its definition's text, as in the expanded view;
     *   the editor bridge keeps the authored uses, which read as no text.
     * @param \MarkupCarve\Carve\Html\Typed\TypedCopyFiles|null $copyFiles The file of each reference in a snippet
     *   copy of an expanded view.
     * @param bool $export Resolve for an export, which writes every kind: a kind the readonly renderer does not write
     *   is walked through its schema slots, and the table columns are left to the export (C2-A-089).
     * @param bool $captions Walk the caption of a claimed list table with its fallback, as the text exports write them.
     */
    public function __construct(
        private readonly Options $o,
        private readonly bool $wholeTree = false,
        private readonly bool $expandUses = true,
        private readonly ?TypedCopyFiles $copyFiles = null,
        private readonly bool $export = false,
        bool $captions = false,
    ) {
        // C2-X-032: an extension node a renderer claims is walked through its view, as the renderer walks it.
        $this->extensionView = $o->rendered === [] && !$captions ? null : new TypedExtensionView($o->rendered, $captions);
        $this->fences = $this->extensionView ?? new TypedExtensionView([]);
    }

    /**
     *   object twice, a kind the readonly renderer does not write, or a table whose column
     *   alignment no longer follows its head.
     */
    public function resolve(Document $view, ?ReferenceTargets $targets = null): TypedResolution
    {
        $this->extensionView?->declare($view);
        $this->walker = $this->wholeTree ? new NodeWalker($view) : null;
        $this->slots = $this->walker ?? ($this->export ? new NodeWalker($view) : null);
        $this->results = new WeakMap();
        $this->noteNumbers = new WeakMap();
        $this->seen = new WeakMap();
        $this->visited = new WeakMap();
        $this->headings = new WeakMap();
        $this->scopes = new WeakMap();
        $this->resolution = new TypedResolution($this->results, $this->o->parseIds, $this->visited, $this->extensionView);
        $quotes = $this->o->smartTypography ? $this->o->quotes : null;
        // Results not derived yet read as unresolved, as the engine clears them before it resolves again.
        $this->plain = new TypedPlainText(false, $quotes, resolution: $this->resolution);
        $this->labels = new TypedPlainText(false, $quotes, $this->o->symbols, $this->resolution);
        $this->plain->useText = $this->expandUses ? $this->useText(...) : null;
        $this->copyBudget = Expander::budgetFor(max(0, $view->srcByteLength ?? 0));
        $this->definitions($view);
        foreach ($view->children as $block) {
            $found = [];
            $this->collect([$block], $found);
            $this->headings[$block] ??= $found;
        }
        (new TypedTitleCopies())->scope($view, $this->scopes);
        $this->numberNotes($view);
        $this->resolution->notes = $this->notes;
        $ranges = $this->ranges($view);
        $this->headingIds($ranges);
        $this->captions($ranges);
        $this->references();
        $targets?->addIds($this->xrefIds);

        return $this->resolution;
    }

    private function definitions(Document $view): void
    {
        $this->top = new TypedViewScope($view->children);
        $this->scope = $this->top;
    }

    /**
     * C2-N-053: the blocks of an expanded include are a file of their own, whose definitions its uses look up first.
     *
     * @param \MarkupCarve\Carve\Ast\Node\IncludeNode $include
     * @param array<object> $blocks
     * @param list<\MarkupCarve\Carve\Ast\Node\Heading> $headings
     */
    private function collectInclude(IncludeNode $include, array $blocks, array &$headings): void
    {
        $outer = $this->scope;
        $this->scope = $this->scopes[$include] = new TypedViewScope($blocks, $outer);
        try {
            $this->collect($blocks, $headings);
        } finally {
            $this->scope = $outer;
        }
    }

    /**
     * One walk of a block: the authored ids it takes, its headings and the uses the references pass resolves.
     *
     * @param array<object> $nodes
     * @param list<\MarkupCarve\Carve\Ast\Node\Heading> $headings
     */
    private function collect(array $nodes, array &$headings): void
    {
        foreach ($nodes as $node) {
            if ($node instanceof SnippetDefinition) {
                $this->snippetDefinition($node, $headings);

                continue;
            }
            [$attrs, $children] = $this->walkChildren($node, $this->o->rendered !== []);
            // The engine takes no id of an include node.
            if ($attrs?->id !== null && !$node instanceof IncludeNode && !$this->inDefinition) {
                $this->taken[$attrs->id] = true;
            }
            if (!$node instanceof Text) {
                $this->visited[$node] = true;
                if ($this->walker === null && !$this->inDefinition) {
                    $this->once($node);
                }
            }
            if ($node instanceof Heading) {
                $headings[] = $node;
            } elseif ($node instanceof Link || $node instanceof Image || $node instanceof Xref || $node instanceof Abbreviation) {
                $this->uses[] = $node;
                $this->inScope($node);
            } elseif ($node instanceof FootnoteRef) {
                $this->inScope($node);
            } elseif ($node instanceof Table) {
                if ($this->walker === null && !$this->export) {
                    $this->checkAlignment($node);
                }
                $this->collect($node->columns, $headings);
            }
            if ($node instanceof IncludeNode && $node->children !== null) {
                $this->collectInclude($node, $children, $headings);

                continue;
            }
            if ($node instanceof Footnote) {
                // An included definition is read as a note, not with the block it stands in.
                $found = [];
                $this->collect($children, $found);
                $this->headings[$node] = $found;

                continue;
            }
            $this->collect($children, $headings);
        }
    }

    /**
     * Records the file of a node that stands in an included file.
     */
    private function inScope(object $node): void
    {
        if ($this->scope !== $this->top) {
            $this->scopes[$node] = $this->scope;
        }
    }

    private function scopeOf(object $node): TypedViewScope
    {
        // C2-N-092: a copy resolves in the file of its snippet definition.
        $file = $this->copyFiles?->fileOf($node);
        if ($file !== null) {
            return $file instanceof IncludeNode ? $this->scopes[$file] ?? $this->top : $this->top;
        }

        return $this->scopes[$node] ?? $this->top;
    }

    /**
     * C2-N-090: a definition writes nothing at its place; its references resolve for the copies, which write its nodes.
     *
     * @param \MarkupCarve\Carve\Ast\Node\SnippetDefinition $node
     * @param list<\MarkupCarve\Carve\Ast\Node\Heading> $headings
     */
    private function snippetDefinition(SnippetDefinition $node, array &$headings): void
    {
        $this->snippets[$node->name] ??= $node;
        $outer = $this->inDefinition;
        $this->inDefinition = true;
        try {
            $this->collect($node->children, $headings);
        } finally {
            $this->inDefinition = $outer;
        }
    }

    /**
     * C2-N-091, C2-N-093: the plain text of a use's copy, or its spelling where no copy is written. The text read is
     * bounded by the copy budgets (C2-N-094); past them the engine path refuses the uses.
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    private function useText(SnippetUse $use): string
    {
        $def = $this->snippets[$use->name] ?? null;
        if ($def === null || isset($this->copying[spl_object_id($def)]) || count($this->copying) + 1 > Expander::DEPTH) {
            return Syntax::spelling($use->name);
        }
        [$count, $bytes] = $this->copySizes[spl_object_id($def)] ??= $this->plain->sizeOf($def->children);
        $this->copyNodes += $count;
        $this->copyCost += Expander::NODE_COST * $count + $bytes;
        if ($this->copyNodes > Expander::NODES || $this->copyCost > $this->copyBudget) {
            throw new UnsupportedNode();
        }
        $this->copying[spl_object_id($def)] = true;
        try {
            return $this->plain->of($def->children);
        } finally {
            unset($this->copying[spl_object_id($def)]);
        }
    }

    /**
     * The attributes and child nodes of a node; on a whole tree, a kind the view refuses gives its slots' nodes.
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     *
     * @return array{0: \MarkupCarve\Carve\Ast\Value\Attributes|null, 1: array<object>}
     */
    private function walkChildren(object $node, bool $claimed): array
    {
        if ($node instanceof SnippetUse || $node instanceof SnippetDefinition) {
            return [null, []];
        }
        if ($this->inDefinition && $this->walker !== null && ($node instanceof BlockExtension || $node instanceof InlineExtension)) {
            // A definition resolves for its copies, through every list of an extension node it holds.
            return [$node->attrs, $this->walker->children($node)];
        }
        if ($node instanceof BlockExtension && $this->extensionView === null && $this->fences->captionedFence($node) !== null) {
            return [$node->attrs, $this->fences->kids($node)];
        }
        try {
            return $this->viewChildrenOf($node, $claimed);
        } catch (UnsupportedNode $refused) {
            if (!$claimed && ($node instanceof LeafExtension || $node instanceof InlineExtension)) {
                return $this->unclaimedChildren($node, $refused);
            }
            if ($this->slots === null) {
                throw $refused;
            }

            return [
                $node instanceof Attributed ? $node->attributes() : null,
                $node instanceof Node ? $this->slots->children($node) : [],
            ];
        }
    }

    /**
     * Results and the render's own ids (notes, admonition titles) go by node identity, so a view holding one object
     * twice takes the engine path, which copies it. Plain text holds neither.
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    private function once(object $node): void
    {
        if (isset($this->seen[$node])) {
            throw new UnsupportedNode();
        }
        $this->seen[$node] = true;
    }

    /**
     * C2-A-089: a table a transform built or changed may need column results the parse did not give it.
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    private function checkAlignment(Table $table): void
    {
        $alignment = new TypedTableAlignment($table->children);
        foreach ($table->columns as $at => $column) {
            $resolved = $alignment->column($at, $column->align, $column->valign, $column->width);
            if ($resolved->resolvedAlign !== $column->resolvedAlign || $resolved->resolvedValign !== $column->resolvedValign) {
                throw new UnsupportedNode();
            }
        }
    }

    /**
     * C2-H-087: references of the body first, in document order, then those inside the notes, note by note in
     * number order. The queue grows while it is read: a note can reference a later note.
     */
    private function numberNotes(Document $view): void
    {
        foreach ($view->children as $block) {
            if (!$block instanceof Footnote) {
                $this->noteRefs([$block]);
            }
        }
        for ($at = 0; isset($this->notes[$at]); $at++) {
            $this->noteRefs($this->notes[$at]->children);
        }
    }

    /**
     * The marks in `$nodes`; an inline footnote's content waits for its turn as a note.
     *
     * @param array<object> $nodes
     */
    private function noteRefs(array $nodes): void
    {
        foreach ($nodes as $node) {
            // Definitions inside expanded includes stand among their file's blocks, not in the body's note walk.
            if ($node instanceof Footnote) {
                continue;
            }
            if ($node instanceof InlineFootnote) {
                $this->notes[] = $node;
                $this->results[$node] = count($this->notes);

                continue;
            }
            if ($node instanceof FootnoteRef) {
                $this->noteRef($node);
            }
            $this->noteRefs($this->walkChildren($node, false)[1]);
        }
    }

    private function noteRef(FootnoteRef $mark): void
    {
        $definition = $this->scopeOf($mark)->footnote($mark->key);
        if ($definition === null) {
            return;
        }
        if (!isset($this->noteNumbers[$definition])) {
            $this->notes[] = $definition;
            $this->noteNumbers[$definition] = count($this->notes);
        }
        $this->results[$mark] = $this->noteNumbers[$definition];
    }

    /**
     * The body's blocks, then the footnote definitions in note order: an unused definition is never visited.
     *
     * @return list<\MarkupCarve\Carve\Ast\BlockContent>
     */
    private function ranges(Document $view): array
    {
        $ranges = [];
        foreach ($view->children as $block) {
            if (!$block instanceof Footnote) {
                $ranges[] = $block;
            }
        }
        foreach ($this->notes as $note) {
            if ($note instanceof Footnote) {
                $ranges[] = $note;
            }
        }

        return $ranges;
    }

    /**
     * C2-H-022 to C2-H-025: generated ids in that order, then the targets of heading text and ids.
     *
     * @param list<\MarkupCarve\Carve\Ast\BlockContent> $ranges
     */
    private function headingIds(array $ranges): void
    {
        $mode = $this->o->parseIds ? $this->o->missingIds ?? HeadingIds::Off : $this->o->headingIds;
        $missing = [];
        foreach ($ranges as $block) {
            foreach ($this->headings[$block] ?? [] as $heading) {
                if ($heading->attrs?->id !== null) {
                    continue;
                }
                if ($this->o->parseIds) {
                    if ($heading->generatedId !== null) {
                        $this->taken[$heading->generatedId] = true;
                    } else {
                        $missing[] = $heading;
                    }
                } elseif ($mode !== HeadingIds::Off) {
                    $this->generateId($heading, $mode);
                }
            }
        }
        foreach ($mode === HeadingIds::Off ? [] : $missing as $heading) {
            $this->generateId($heading, $mode);
        }
        $this->headingTargets($ranges);
    }

    /**
     * C2-I-084, C2-H-095: the first heading in that order is the target of its text and of its id.
     *
     * @param list<\MarkupCarve\Carve\Ast\BlockContent> $ranges
     */
    private function headingTargets(array $ranges): void
    {
        foreach ($ranges as $block) {
            foreach ($this->headings[$block] ?? [] as $heading) {
                $id = $heading->attrs->id ?? $this->resolution->headingId($heading);
                if ($id === null) {
                    continue;
                }
                $plain = Resolver::nfc(Chars::fold($this->plain->of($heading->children)));
                if ($plain !== '') {
                    $this->headingKeys[$plain] ??= $id;
                }
                $this->xrefIds[Resolver::nfc($id)] ??= $id;
            }
        }
    }

    private function generateId(Heading $heading, HeadingIds $mode): void
    {
        $slug = Slug::of($this->plain->of($heading->children), $mode);
        $next = $this->suffix[$slug] ?? 2;
        $id = $slug;
        while (isset($this->taken[$id])) {
            $id = $slug . '-' . $next++;
        }
        $this->suffix[$slug] = $next;
        $this->taken[$id] = true;
        $this->results[$heading] = $id;
    }

    /**
     * C2-H-149, C2-H-150, C2-H-170: caption numbers per sequence key in document order, a block before the blocks
     * inside it.
     *
     * @param list<\MarkupCarve\Carve\Ast\BlockContent> $ranges
     */
    private function captions(array $ranges): void
    {
        foreach ($ranges as $block) {
            $this->captionsIn($block instanceof Footnote ? $block->children : [$block], false, false);
        }
    }

    /**
     * @param array<object> $nodes
     * @param bool $owned Inside a block whose caption has a number mark: an equation takes no number (C2-H-151).
     * @param bool $panels The nodes are the blocks of a figure group, whose panels take no number (C2-H-066).
     */
    private function captionsIn(array $nodes, bool $owned, bool $panels): void
    {
        foreach ($nodes as $node) {
            if ($node instanceof Footnote) {
                continue;
            }
            [$attrs, $children] = $this->walkChildren($node, false);
            $panel = $panels && $this->isPanel($node);
            $mark = $this->mark($node);
            $inner = $owned;
            if ($mark !== null) {
                if (!$panel) {
                    $this->results[$mark[0]] = $this->next(rtrim($this->labels->of($mark[1]), " \t\n\r\u{00A0}"));
                    $this->target($node instanceof IncludeNode ? null : $attrs?->id);
                }
                $inner = true;
            }
            if ($node instanceof Math && !$owned && $node->display && $node->numberPrefix !== null) {
                $this->results[$node] = $this->next($node->numberPrefix);
            }
            if ($node instanceof FigureGroup) {
                if ($mark !== null) {
                    $this->panelTargets($node);
                }
                $this->captionsIn($children, $inner, true);

                continue;
            }
            $this->captionsIn($children, $inner, false);
        }
    }

    /**
     * Resolver::captionMark(): the first caption number in the top-level inlines of a block's caption, and the label
     * before it (C2-B-207).
     *
     * @return array{0: \MarkupCarve\Carve\Ast\Node\CaptionNumber, 1: list<\MarkupCarve\Carve\Ast\InlineContent>}|null
     */
    private function mark(object $node): ?array
    {
        // C2-N-073: an expanded include's caption is numbered on the child it was copied to.
        $caption = $node instanceof IncludeNode && $node->children !== null ? null : $this->captionOf($node);
        foreach ($caption === null ? [] : $caption->children as $block) {
            $before = [];
            $inlines = $block instanceof Paragraph || $block instanceof Heading || $block instanceof LeafExtension ? $block->children : [];
            foreach ($inlines as $inline) {
                if ($inline instanceof CaptionNumber) {
                    return [$inline, $before];
                }
                $before[] = $inline;
            }
        }

        return null;
    }

    private function captionOf(object $node): ?Caption
    {
        if ($node instanceof BlockExtension) {
            // A claimed fence's caption is numbered through its extension node, as the engine does.
            return $this->fences->captionedFence($node)?->caption;
        }

        return $node instanceof Paragraph || $node instanceof CodeBlock || $node instanceof BlockQuote || $node instanceof Table
            || $node instanceof FigureGroup || $node instanceof IncludeNode ? $node->caption : null;
    }

    /**
     * Resolver::isPanel(): a table, or a captioned paragraph, code block or quote, inside a figure group.
     */
    private function isPanel(object $node): bool
    {
        return $node instanceof Table
            || ($node instanceof Paragraph || $node instanceof CodeBlock || $node instanceof BlockQuote || $node instanceof BlockExtension)
                && $this->captionOf($node) !== null;
    }

    /**
     * C2-H-066: the panels of a numbered group are targets by their own ids.
     */
    private function panelTargets(FigureGroup $group): void
    {
        foreach ($group->children as $child) {
            if ($this->isPanel($child)) {
                $this->target($this->panelId($child));
            }
        }
    }

    private function panelId(object $panel): ?string
    {
        return $panel instanceof Table || $panel instanceof Paragraph || $panel instanceof CodeBlock || $panel instanceof BlockQuote
            || $panel instanceof BlockExtension ? $panel->attrs?->id : null;
    }

    private function target(?string $id): void
    {
        if ($id !== null) {
            $this->xrefIds[Resolver::nfc($id)] ??= $id;
        }
    }

    private function next(string $key): int
    {
        $this->sequence[$key] = ($this->sequence[$key] ?? 0) + 1;

        return $this->sequence[$key];
    }

    /**
     * Link, image and cross-reference destinations and abbreviation expansions.
     */
    private function references(): void
    {
        foreach ($this->uses as $node) {
            if ($node instanceof Xref) {
                $target = $this->xrefIds[Resolver::nfc($node->key)] ?? null;
                if ($target !== null) {
                    $this->results[$node] = '#' . $target;
                }
            } elseif ($node instanceof Abbreviation) {
                $definition = $this->scopeOf($node)->abbreviation($node->key);
                if ($definition !== null) {
                    $this->results[$node] = $definition->expansion;
                }
            } elseif ($this->resolution->isReferenceUse($node)) {
                $this->linkReference($node, (string)$node->key);
            }
        }
    }

    /**
     * C2-I-081 to C2-I-084: link definitions first, then the headings for a link.
     */
    private function linkReference(Link|Image $node, string $key): void
    {
        $definition = $this->scopeOf($node)->link($key);
        if ($definition !== null) {
            $this->results[$node] = new TypedReference($definition->href, $definition->tooltip, $definition);

            return;
        }
        if ($node instanceof Image || $node->refForm === RefForm::Shortcut || $this->headingKeys === []) {
            return;
        }
        $plain = $this->plainKeys[$key] ??= Resolver::nfc(Chars::fold(PlainText::of(
            InlineRunner::parse($key, [0, strlen($key)], new InlineContext()),
            quotes: $this->o->textQuotes(),
        )));
        if ($plain !== '' && isset($this->headingKeys[$plain])) {
            $this->results[$node] = new TypedReference('#' . $this->headingKeys[$plain]);
        }
    }
}
