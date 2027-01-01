<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Export\Typed;

use MarkupCarve\Carve\Ast\BlockContent;
use MarkupCarve\Carve\Ast\Enum\BlockExtensionForm;
use MarkupCarve\Carve\Ast\Enum\SnippetMode;
use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Admonition;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\BlockQuote;
use MarkupCarve\Carve\Ast\Node\Caption;
use MarkupCarve\Carve\Ast\Node\CellParagraph;
use MarkupCarve\Carve\Ast\Node\Code;
use MarkupCarve\Carve\Ast\Node\CodeBlock;
use MarkupCarve\Carve\Ast\Node\DefinitionDescription;
use MarkupCarve\Carve\Ast\Node\DefinitionList;
use MarkupCarve\Carve\Ast\Node\DefinitionTerm;
use MarkupCarve\Carve\Ast\Node\Delete;
use MarkupCarve\Carve\Ast\Node\Directive;
use MarkupCarve\Carve\Ast\Node\Div;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Emphasis;
use MarkupCarve\Carve\Ast\Node\FigureGroup;
use MarkupCarve\Carve\Ast\Node\Footnote;
use MarkupCarve\Carve\Ast\Node\FootnoteRef;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Node\Highlight;
use MarkupCarve\Carve\Ast\Node\IncludeNode;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\InlineFootnote;
use MarkupCarve\Carve\Ast\Node\Insert;
use MarkupCarve\Carve\Ast\Node\LeafExtension;
use MarkupCarve\Carve\Ast\Node\Line;
use MarkupCarve\Carve\Ast\Node\LineBlock;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\ListItem;
use MarkupCarve\Carve\Ast\Node\ListNode;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Ruby;
use MarkupCarve\Carve\Ast\Node\Section;
use MarkupCarve\Carve\Ast\Node\SmallCaps;
use MarkupCarve\Carve\Ast\Node\SnippetDefinition;
use MarkupCarve\Carve\Ast\Node\SnippetUse;
use MarkupCarve\Carve\Ast\Node\Span;
use MarkupCarve\Carve\Ast\Node\Strike;
use MarkupCarve\Carve\Ast\Node\Strong;
use MarkupCarve\Carve\Ast\Node\Subscript;
use MarkupCarve\Carve\Ast\Node\Superscript;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\Node\TableBody;
use MarkupCarve\Carve\Ast\Node\TableCell;
use MarkupCarve\Carve\Ast\Node\TableFoot;
use MarkupCarve\Carve\Ast\Node\TableHead;
use MarkupCarve\Carve\Ast\Node\TableRow;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\Node\Underline;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Ast\Value\NodeSlots;
use MarkupCarve\Carve\Html\Typed\TypedCopyCarriers;
use MarkupCarve\Carve\Html\Typed\TypedCopyFiles;
use MarkupCarve\Carve\Html\Typed\TypedViewOrigins;
use MarkupCarve\Carve\Snippet\Expander;
use MarkupCarve\Carve\Snippet\SlotRefusals;
use MarkupCarve\Carve\Snippet\Syntax;

/**
 * C2-N-090 to C2-N-094 for the Markdown export: the readonly document with each snippet use replaced by a copy of
 * its definition, as the engine's expansion pass leaves the export's tree. A copy has no position and no authored id;
 * its references resolve again (TypedMarkdownCopyRefs). The export reports none of the pass's findings.
 *
 * @internal
 */
final class TypedMarkdownSnippets
{
    /**
     * The first definition of each name in document order.
     *
     * @var array<string, \MarkupCarve\Carve\Ast\Node\SnippetDefinition>
     */
    private array $registry = [];

    /**
     * The expanded includes around the first definition of each name, innermost first: a copy resolves in the
     * definition's file (C2-N-092).
     *
     * @var array<string, array<int, \MarkupCarve\Carve\Ast\Node\IncludeNode>>
     */
    private array $scopes = [];

    /**
     * The definitions being copied, by object id.
     *
     * @var array<int, true>
     */
    private array $stack = [];

    private int $depth;

    private TypedSnippetBudget $budget;

    private TypedMarkdownCopy $copier;

    private TypedStandIns $standIns;

    private SlotRefusals $slotRefusals;

    private bool $strip = false;

    /**
     * Whether a heading took a copy: the engine then gives the headings new ids and resolves every reference to them
     * again (ExportHeadingIds), which the readonly export does not do.
     */
    public bool $headingCopies = false;

    /**
     * The uses the expansion wrote as their spelling (C2-N-093, C2-N-094).
     */
    public int $refused = 0;

    private string $refusal = '';

    /**
     * C2-H-215: under roundtrip an inline copy that does not render as one element takes a span for its carriers.
     */
    public bool $roundtrip = false;

    /**
     * Under `roundtrip`, the carriers of the placed copies, numbered in the order the engine's expansion admits them.
     */
    public ?TypedCopyCarriers $carriers = null;

    private int $admitted = 0;

    /**
     * Set for a render view, which marks each placed copy with the use it came from.
     */
    private ?TypedViewOrigins $origins = null;

    private TypedCopyFiles $copyFiles;

    private TypedCaptionUses $captions;

    public function __construct(Document $doc, TypedMarkdownCopyRefs $refs)
    {
        $limits = Expander::$testLimits ?? [];
        $this->depth = $limits['snippetDepth'] ?? Expander::DEPTH;
        $this->budget = new TypedSnippetBudget($limits['snippetNodes'] ?? Expander::NODES, Expander::budgetFor($doc->srcByteLength ?? 0));
        $this->captions = new TypedCaptionUses();
        $this->standIns = new TypedStandIns();
        $this->slotRefusals = new SlotRefusals();
        $this->copyFiles = new TypedCopyFiles($doc);
        $this->copier = new TypedMarkdownCopy($refs, $this->standIns, $this->copyFiles);
        $this->register($doc->children, []);
    }

    public function expand(Document $doc): Document
    {
        return $doc->withChildren($this->blocks($doc->children));
    }

    /**
     * The file of each reference in a placed copy (C2-N-092).
     */
    public function copyFiles(): TypedCopyFiles
    {
        return $this->copyFiles;
    }

    /**
     * The authored node each placed node stands for.
     */
    public function standIns(): TypedStandIns
    {
        return $this->standIns;
    }

    /**
     * Whether the copies took at most half of the node limit and of the derived-text budget, well inside the point
     * where the engine's own count refuses a use.
     */
    public function withinHalfBudgets(): bool
    {
        return $this->budget->isHalfLeft();
    }

    /**
     * The authored use a use in a copy stands for, or null for a use of the document itself.
     */
    private function authoredUse(SnippetUse $use): ?SnippetUse
    {
        $authored = $this->standIns->of($use);

        return $this->stack === [] || !$authored instanceof SnippetUse ? null : $authored;
    }

    /**
     * The first definition of each name, in document order.
     *
     * @return list<\MarkupCarve\Carve\Ast\Node\SnippetDefinition>
     */
    public function definitions(): array
    {
        return array_values($this->registry);
    }

    /**
     * Expands as `expand()` and marks each placed copy with its origin in `$origins` (C2-T-054).
     */
    public function expandWithOrigins(Document $doc, TypedViewOrigins $origins): Document
    {
        $this->origins = $origins;
        $this->copier->origins = $origins;
        try {
            return $this->expand($doc);
        } finally {
            $this->origins = null;
            $this->copier->origins = null;
        }
    }

    /**
     * The document as the cross-reference walk reads it: without snippet definitions and uses, an extension as the
     * plain container of what it shows.
     */
    public function targets(Document $doc): Document
    {
        $this->strip = true;
        try {
            return $doc->withChildren($this->blocks($doc->children));
        } finally {
            $this->strip = false;
        }
    }

    /**
     * Expander::registry(): definitions count where they stand, in containers and expanded includes too.
     *
     * @param array<object> $nodes
     * @param array<int, \MarkupCarve\Carve\Ast\Node\IncludeNode> $includes The expanded includes around them, innermost first.
     */
    private function register(array $nodes, array $includes): void
    {
        foreach ($nodes as $node) {
            if ($node instanceof SnippetDefinition && !isset($this->registry[$node->name])) {
                $this->registry[$node->name] = $node;
                $this->scopes[$node->name] = $includes;
            } elseif (!$node instanceof InlineContent && !$node instanceof Paragraph && !$node instanceof Heading) {
                $this->register($this->blockKids($node), $node instanceof IncludeNode ? [$node, ...$includes] : $includes);
            }
        }
    }

    /**
     * The block lists below a block that may hold a definition.
     *
     * @return array<object>
     */
    private function blockKids(object $node): array
    {
        return match (true) {
            $node instanceof IncludeNode => $node->children ?? [],
            $node instanceof BlockQuote, $node instanceof ListNode, $node instanceof ListItem, $node instanceof Div,
            $node instanceof Admonition, $node instanceof Directive, $node instanceof Footnote, $node instanceof Section,
            $node instanceof DefinitionList, $node instanceof DefinitionDescription, $node instanceof Table,
            $node instanceof TableHead, $node instanceof TableBody, $node instanceof TableFoot, $node instanceof TableRow,
            $node instanceof TableCell, $node instanceof FigureGroup => $node->children,
            // The slots hold the blocks of the fallback again (C2-X-032).
            $node instanceof BlockExtension => [...$node->children, ...$node->fallback],
            default => [],
        };
    }

    /**
     * Expander::walkRange() over inline content: each use replaced by its copy; the same array where nothing changed.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\InlineContent> $list
     *
     * @return array<int, \MarkupCarve\Carve\Ast\InlineContent>
     */
    private function inlines(array $list): array
    {
        $out = [];
        $changed = false;
        foreach ($list as $node) {
            if ($node instanceof SnippetUse) {
                array_push($out, ...($this->strip ? [] : $this->inlineUse($node)));
                $changed = true;

                continue;
            }
            $walked = $this->inline($node);
            if ($walked !== $node) {
                $this->standIns->carry($node, $walked);
                $this->copyFiles->carry($node, $walked);
            }
            $changed = $changed || $walked !== $node;
            $out[] = $walked;
        }

        return $changed ? $out : $list;
    }

    /**
     * Expander::walkRange() over blocks: a block use is the paragraph of its copy; a definition is not walked.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\BlockContent> $list
     *
     * @return array<int, \MarkupCarve\Carve\Ast\BlockContent>
     */
    private function blocks(array $list): array
    {
        $out = [];
        $changed = false;
        foreach ($list as $node) {
            if ($this->strip && ($node instanceof SnippetDefinition || $node instanceof SnippetUse)) {
                $changed = true;

                continue;
            }
            $walked = $node instanceof SnippetUse ? $this->blockUse($node) : $this->block($node);
            $changed = $changed || $walked !== $node;
            $out[] = $walked;
        }

        return $changed ? $out : $list;
    }

    /**
     * The lists of list items, terms and descriptions, table parts, cells and lines.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $list
     *
     * @return array<int, \MarkupCarve\Carve\Ast\Node>
     */
    private function parts(array $list): array
    {
        $out = [];
        $changed = false;
        foreach ($list as $node) {
            $walked = $node instanceof SnippetUse ? $this->blockUse($node) : $this->part($node);
            $changed = $changed || $walked !== $node;
            $out[] = $walked;
        }

        return $changed ? $out : $list;
    }

    private function inline(InlineContent $node): InlineContent
    {
        if ($node instanceof InlineExtension) {
            return $this->inlineExtension($node);
        }
        if ($node instanceof Ruby) {
            return $this->ruby($node);
        }
        if (
            $node instanceof Emphasis || $node instanceof Strong || $node instanceof Delete || $node instanceof Insert
            || $node instanceof Highlight || $node instanceof Strike || $node instanceof Subscript
            || $node instanceof Superscript || $node instanceof Underline || $node instanceof Span || $node instanceof SmallCaps
            || $node instanceof Link || $node instanceof InlineFootnote
        ) {
            $children = $this->inlines($node->children);

            return $children === $node->children ? $node : $node->withChildren($children);
        }

        return $node;
    }

    /**
     * A supplied tree's ruby with the uses of each base and annotation expanded.
     */
    private function ruby(Ruby $node): Ruby
    {
        $pairs = [];
        foreach ($node->pairs as $pair) {
            $base = $this->inlines($pair->base);
            $annotation = $this->inlines($pair->annotation);
            $pairs[] = $base === $pair->base && $annotation === $pair->annotation
                ? $pair
                : $pair->withBase($base)->withAnnotation($annotation);
        }

        return $pairs === $node->pairs ? $node : $node->withPairs($pairs);
    }

    /**
     * An inline extension with the uses of its content and its fallback expanded; for the targets, a span of the
     * content its plain text reads.
     */
    private function inlineExtension(InlineExtension $node): InlineContent
    {
        if ($this->strip) {
            return new Span($node->name === 'index' ? [] : $this->inlines($node->children));
        }
        $children = $this->inlines($node->children);
        $slots = $this->slots($node->slots);
        $fallback = $node->fallback;
        if ($fallback !== null) {
            $fallback = $this->copier->inFallback(fn () => $this->inlines($fallback));
        }
        $node = $children === $node->children ? $node : $node->withChildren($children);
        $node = $slots === $node->slots ? $node : $node->withSlots($slots);

        return $fallback === $node->fallback ? $node : $node->withFallback($fallback);
    }

    private function titled(Div|Admonition|Directive $node): Div|Admonition|Directive
    {
        $children = $this->blocks($node->children);
        $node = $children === $node->children ? $node : $node->withChildren($children);
        $title = $node->title === null ? null : $this->inlines($node->title);

        return $title === $node->title ? $node : $node->withTitle($title);
    }

    private function extension(LeafExtension|BlockExtension $node): Node&BlockContent
    {
        if ($node instanceof BlockExtension) {
            return $this->blockExtension($node);
        }
        $children = $this->inlines($node->children);
        if ($this->strip) {
            return new Paragraph($children);
        }

        return $children === $node->children ? $node : $node->withChildren($children);
    }

    /**
     * A block extension with the uses of its blocks and its fallback expanded; for the targets, a div of what the walk
     * of the engine enters (Walk::extensionView()).
     */
    private function blockExtension(BlockExtension $node): Node&BlockContent
    {
        if ($this->strip) {
            return $this->claimedFence($node) ?? new Div($this->blocks($node->fallback !== [] ? $node->fallback : $node->children));
        }
        $place = $this->slotRefusals->place();
        $children = $this->blocks($node->children);
        $slots = $this->slots($node->slots);
        if (!$this->copier->isInFallback()) {
            $this->slotRefusals->enterFallback($place);
        }
        $fallback = $this->copier->inFallback(fn () => $this->blocks($node->fallback));
        $node = $children === $node->children ? $node : $node->withChildren($children);
        $node = $slots === $node->slots ? $node : $node->withSlots($slots);

        return $fallback === $node->fallback ? $node : $node->withFallback($fallback);
    }

    /**
     * ClaimedFence::captioned(): a claimed fence whose fallback is one captioned code block is the captioned target,
     * with the extension's attributes.
     */
    private function claimedFence(BlockExtension $node): ?CodeBlock
    {
        $fence = count($node->fallback) === 1 ? $node->fallback[0] : null;
        if (!$fence instanceof CodeBlock || $fence->caption === null) {
            return null;
        }
        $fenced = $node->source !== null
            ? $node->source->form === BlockExtensionForm::Fence
            : $node->children === [] && $node->slots === null;

        return $fenced ? $fence->withAttrs($node->attrs) : null;
    }

    /**
     * Expander::eachList() enters the named slots of an extension too: a use there takes its copy in place.
     */
    private function slots(?NodeSlots $slots): ?NodeSlots
    {
        if ($slots === null) {
            return null;
        }
        $items = [];
        $changed = false;
        foreach ($slots->items as $name => $nodes) {
            $items[$name] = $this->slotNodes($nodes);
            $changed = $changed || $items[$name] !== $nodes;
        }

        return $changed ? new NodeSlots($items) : $slots;
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     *
     * @return array<int, \MarkupCarve\Carve\Ast\Node>
     */
    private function slotNodes(array $nodes): array
    {
        $out = [];
        foreach ($nodes as $node) {
            $walked = match (true) {
                $node instanceof SnippetUse => $node->mode === SnippetMode::Block ? [$this->blockUse($node)] : $this->inlineUse($node),
                $node instanceof BlockContent => [$this->part($node)],
                $node instanceof InlineContent => [$this->inline($node)],
                default => [$node],
            };
            foreach ($walked as $kept) {
                if ($kept instanceof Node) {
                    $out[] = $kept;
                }
            }
        }

        return $out === $nodes ? $nodes : $out;
    }

    private function block(BlockContent $node): BlockContent
    {
        return $node instanceof Node ? $this->blockNode($node) : $node;
    }

    private function blockNode(Node&BlockContent $node): Node&BlockContent
    {
        if ($node instanceof Paragraph) {
            $children = $this->inlines($node->children);
            $node = $children === $node->children ? $node : $node->withChildren($children);

            return $node->caption === null ? $node : $node->withCaption($this->caption($node->caption));
        }
        if ($node instanceof Heading) {
            $children = $this->inlines($node->children);
            if ($children === $node->children) {
                return $node;
            }
            $this->headingCopies = true;

            return $node->withChildren($children);
        }
        if ($node instanceof LeafExtension || $node instanceof BlockExtension) {
            return $this->extension($node);
        }
        if ($node instanceof Div || $node instanceof Admonition || $node instanceof Directive) {
            return $this->titled($node);
        }
        if ($node instanceof BlockQuote || $node instanceof FigureGroup) {
            $children = $this->blocks($node->children);
            $node = $children === $node->children ? $node : $node->withChildren($children);

            return $node->caption === null ? $node : $node->withCaption($this->caption($node->caption));
        }
        if ($node instanceof Footnote || $node instanceof Section) {
            $children = $this->blocks($node->children);

            return $children === $node->children ? $node : $node->withChildren($children);
        }

        return $this->rareBlock($node);
    }

    private function rareBlock(Node&BlockContent $node): Node&BlockContent
    {
        if ($node instanceof IncludeNode) {
            $this->captions->pair($node, $this->origins, $this->claimedFence(...));
            $children = $node->children === null ? null : $this->blocks($node->children);
            $authored = $node;
            $node = $children === $node->children ? $node : $node->withChildren($children);

            $node = $this->captions->fallback($node, $this->caption(...));
            // A walk in strip mode only looks for targets; its includes are not those of the expanded tree.
            if ($node !== $authored && !$this->strip) {
                $this->copyFiles->rebuilt($authored, $node);
            }

            return $node;
        }
        if ($node instanceof CodeBlock) {
            $title = $node->title === null ? null : $this->inlines($node->title);
            $node = $title === $node->title ? $node : $node->withTitle($title);

            return $node->caption === null ? $node : $node->withCaption($this->caption($node->caption));
        }
        if ($node instanceof Table) {
            $children = $this->parts($node->children);
            $node = $children === $node->children ? $node : $node->withChildren($children);

            return $node->caption === null ? $node : $node->withCaption($this->caption($node->caption));
        }
        if ($node instanceof ListNode || $node instanceof DefinitionList || $node instanceof LineBlock) {
            $children = $this->parts($node->children);

            return $children === $node->children ? $node : $node->withChildren($children);
        }

        return $node;
    }

    private function part(Node $node): Node
    {
        if ($node instanceof ListItem || $node instanceof DefinitionDescription) {
            $children = $this->blocks($node->children);

            return $children === $node->children ? $node : $node->withChildren($children);
        }
        if ($node instanceof DefinitionTerm || $node instanceof Line || $node instanceof CellParagraph) {
            $children = $this->inlines($node->children);

            return $children === $node->children ? $node : $node->withChildren($children);
        }
        if (
            $node instanceof TableHead || $node instanceof TableBody || $node instanceof TableFoot || $node instanceof TableRow
            || $node instanceof TableCell
        ) {
            $children = $this->parts($node->children);

            return $children === $node->children ? $node : $node->withChildren($children);
        }

        return $node instanceof BlockContent ? $this->blockNode($node) : $node;
    }

    private function caption(Caption $caption): Caption
    {
        $children = $this->blocks($caption->children);

        return $children === $caption->children ? $caption : $caption->withChildren($children);
    }

    /**
     * Expander::expandUse() for an inline use: the copy, in a span where the definition has attributes, or the
     * spelling of a use that is not expanded.
     *
     * @return array<int, \MarkupCarve\Carve\Ast\InlineContent>
     */
    private function inlineUse(SnippetUse $use): array
    {
        $copy = $this->copy($use);
        $placed = match (true) {
            $copy === null => [new Text(Syntax::spelling($use->name), pos: $use->pos)],
            $copy->attrs === null && !$copy->wrapped => $copy->children,
            default => [new Span($copy->children, attrs: $copy->attrs)],
        };
        $this->origins?->place($placed, $copy === null ? $this->origins->originOf($use) : $copy->origin);
        if ($copy !== null && $copy->number > 0 && count($placed) === 1) {
            $this->hold($placed[0], $copy, $use, true);
        }
        if ($copy === null) {
            $source = $this->captions->source($use);
            $this->refuse($placed[0], $source, $use);
        }
        $this->captions->remember($use, $placed, $copy === null, $this->origins, $this->copyFiles);
        if ($copy === null || $copy->attrs !== null || $copy->wrapped) {
            $this->standIns->set($placed[0], $this->standIns->of($use));
        }

        return $placed;
    }

    /**
     * Expander::expandUse() for a block use (C2-H-214): the paragraph of the copy at the use's line.
     */
    private function blockUse(SnippetUse $use): Paragraph
    {
        $copy = $this->copy($use);
        $placed = $copy === null
            ? new Paragraph([new Text(Syntax::spelling($use->name), pos: $use->pos)], pos: $use->pos)
            : new Paragraph($copy->children, attrs: $copy->attrs, pos: $use->pos);
        $this->origins?->place([$placed], $copy === null ? $this->origins->originOf($use) : $copy->origin);
        if ($copy !== null && $copy->number > 0) {
            $this->hold($placed, $copy, $use, false);
        }
        if ($copy === null) {
            $source = $this->captions->source($use);
            $this->refuse($placed, $source, $use);
        }
        $this->captions->remember($use, [$placed], $copy === null, $this->origins, $this->copyFiles);
        $this->standIns->set($placed, $this->standIns->of($use));

        return $placed;
    }

    /**
     * Expander::refuse(): records `$use`, written as `$placed`.
     */
    private function refuse(Node $placed, SnippetUse $source, SnippetUse $use): void
    {
        $message = $this->budget->message($this->refusal, $use->name, $this->depth);
        $pos = $use->pos;
        $inFallback = $this->copier->isInFallback();
        if (!$this->slotRefusals->repeats($pos->startOffset ?? -1, $pos->endOffset ?? -1, $message ?? '', $inFallback)) {
            $this->standIns->refusals[] = new TypedSnippetRefusal($this->refusal, $placed, $source, $this->authoredUse($use), $message);
        }
    }

    /**
     * The expanded copy of the definition a use names and the attributes of its wrapper, or null for a use that is
     * unresolved, closes a cycle, passes the depth limit or does not fit the budgets (C2-N-093, C2-N-094).
     */
    private function copy(SnippetUse $use): ?TypedSnippetCopy
    {
        $definition = $this->registry[$use->name] ?? null;
        $this->refusal = $this->refusalOf($definition);
        if ($definition === null || $this->refusal !== '') {
            $this->refused++;

            return null;
        }
        $attrs = $definition->attrs === null ? null : new Attributes(null, $definition->attrs->classes, $definition->attrs->keyValues);
        $inline = $use->mode !== SnippetMode::Block;
        $carrier = $inline && $attrs === null && $this->roundtrip
            && !(count($definition->children) === 1 && $this->rendersAsOne($definition->children[0]));
        $wraps = !$inline || $attrs !== null || $carrier;
        $bytes = $wraps ? strlen($inline ? 'span' : 'paragraph') + $this->copier->attrsBytes($attrs) : 0;
        $copy = $this->admittedCopy($definition, $wraps ? 1 : 0, $bytes);
        if ($copy === null) {
            $this->refused++;

            return null;
        }
        $n = $this->roundtrip ? ++$this->admitted : 0;
        $id = spl_object_id($definition);
        $this->stack[$id] = true;
        $outer = $this->origins?->enter($use);
        try {
            $children = $this->inlines($copy);
        } finally {
            unset($this->stack[$id]);
            $origin = $this->origins?->leave($outer);
        }
        if ($n > 0) {
            ($this->carriers ??= new TypedCopyCarriers())->mark($children, $n);
        }

        return new TypedSnippetCopy($children, $attrs, $origin, $carrier, $n);
    }

    /**
     * The copy of a definition, charged with the nodes and bytes of its wrapper, or null where it does not fit.
     *
     * @return array<int, \MarkupCarve\Carve\Ast\InlineContent>|null
     */
    private function admittedCopy(SnippetDefinition $definition, int $nodes, int $bytes): ?array
    {
        // A claim costs less in a slot than as the core content of a fallback.
        $key = ($this->copier->isInFallback() ? 'fallback ' : '') . $definition->name;
        if ($this->budget->refuses($key, $nodes, $bytes)) {
            $this->refusal = $this->budget->refusal($key, $nodes);

            return null;
        }
        $this->copier->reset();
        $this->copier->scope($this->scopes[$definition->name] ?? []);
        $copy = $this->copier->inlines($definition->children);
        $this->budget->costs[$key] = [$this->copier->count, $this->copier->bytes];

        if ($this->budget->admits($this->copier->count + $nodes, $this->copier->bytes + $bytes)) {
            return $copy;
        }
        $this->refusal = $this->budget->refusal($key, $nodes);

        return null;
    }

    /**
     * C2-H-215: the element a copy stands as carries the carriers of its use.
     */
    private function hold(InlineContent|Paragraph $holder, TypedSnippetCopy $copy, SnippetUse $use, bool $inline): void
    {
        $included = ($this->scopes[$use->name] ?? []) !== [];
        ($this->carriers ??= new TypedCopyCarriers())->hold($holder, $copy->number, $inline, $use->name, $included);
    }

    /**
     * Expander::refusal(): the code of a use that is not expanded, or '' where it is.
     */
    private function refusalOf(?SnippetDefinition $definition): string
    {
        return match (true) {
            $definition === null => 'snippet-unresolved',
            isset($this->stack[spl_object_id($definition)]) => 'snippet-cycle',
            count($this->stack) + 1 > $this->depth => 'snippet-depth',
            default => '',
        };
    }

    /**
     * Expander::rendersAsOne(): an element that takes the carriers itself, a link only where no note mark moves out
     * behind it.
     */
    private function rendersAsOne(InlineContent $node): bool
    {
        if (
            $node instanceof Emphasis || $node instanceof Strong || $node instanceof Underline || $node instanceof Strike
            || $node instanceof Highlight || $node instanceof Superscript || $node instanceof Subscript
            || $node instanceof Insert || $node instanceof Delete || $node instanceof Span || $node instanceof Code
        ) {
            return true;
        }
        if (!$node instanceof Link) {
            return false;
        }
        foreach ((new NodeWalker($node))->walk() as $kid) {
            if ($kid instanceof FootnoteRef || $kid instanceof InlineFootnote || $kid instanceof SnippetUse) {
                return false;
            }
        }

        return true;
    }
}
