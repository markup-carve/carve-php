<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use Closure;
use MarkupCarve\Carve\Ast\Enum\SnippetMode;
use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\Node\Admonition;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\BlockQuote;
use MarkupCarve\Carve\Ast\Node\DefinitionDescription;
use MarkupCarve\Carve\Ast\Node\DefinitionList;
use MarkupCarve\Carve\Ast\Node\Directive;
use MarkupCarve\Carve\Ast\Node\Div;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Footnote;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Node\IncludeNode;
use MarkupCarve\Carve\Ast\Node\InlineFootnote;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\ListItem;
use MarkupCarve\Carve\Ast\Node\ListNode;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\SnippetDefinition;
use MarkupCarve\Carve\Ast\Node\SnippetUse;
use MarkupCarve\Carve\Ast\Node\Span;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Html\Escape;
use MarkupCarve\Carve\Html\RenderLog;
use MarkupCarve\Carve\Option\HeadingIds;
use MarkupCarve\Carve\Snippet\Expander;
use MarkupCarve\Carve\Snippet\Syntax;

/**
 * Named snippets over readonly nodes (C2-N-090 to C2-N-094): a use writes the content of the first definition of its
 * name in place, as the engine writes the copy its expansion pass makes. A copy carries no authored id (C2-N-092);
 * an inline use of a definition with attributes is a span, a block use a paragraph at the use (C2-H-214).
 *
 * A definition whose content numbers notes or holds what this renderer does not copy, a block use anywhere but among
 * the document's own blocks, and every refused use under `strictLosses` take the engine path. Each copy is charged
 * against the node budget and the derived-text budget at an upper bound of what the engine charges, so a render that
 * would run out on the engine path runs out here first and takes it.
 *
 * @internal
 */
final class TypedSnippets
{
    use TypedChildren;

    /**
     * The first definition of each name in document order.
     *
     * @var array<string, \MarkupCarve\Carve\Ast\Node\SnippetDefinition>
     */
    private array $registry = [];

    /**
     * The block uses among the blocks of the containers of prose, by object id.
     *
     * @var array<int, true>
     */
    private array $blockUses = [];

    /**
     * The paragraph each block use writes, by the use's object id: its copy, or its spelling.
     *
     * @var array<int, \MarkupCarve\Carve\Ast\Node\Paragraph>
     */
    private array $paragraphs = [];

    /**
     * The definition of each copy paragraph, by the paragraph's object id.
     *
     * @var array<int, \MarkupCarve\Carve\Ast\Node\SnippetDefinition>
     */
    private array $copyOf = [];

    /**
     * The inline uses in a paragraph of prose, by object id: no generated id, number or label is derived from them.
     *
     * @var array<int, true>
     */
    private array $proseUses = [];

    /**
     * The definitions being written, by object id (C2-N-093).
     *
     * @var array<int, true>
     */
    private array $stack = [];

    /**
     * The node count and the bytes of the copy of each definition, by object id.
     *
     * @var array<int, array{0: int, 1: int}>
     */
    private array $costs = [];

    private int $nodes = 0;

    /**
     * The nodes and the cost of the copies reportRefused() walked, bounded like the copies.
     */
    private int $walkNodes = 0;

    private int $walkCost = 0;

    /**
     * The nodes and the cost the plain text of uses has read so far, bounded like the copies (C2-N-094).
     */
    private int $textNodes = 0;

    private int $textCost = 0;

    private bool $registered = false;

    /**
     * The names whose first definition stands in an expanded include.
     *
     * @var array<string, true>
     */
    private array $included = [];

    /**
     * Under `roundtrip`, the carriers of the admitted uses; null where the walk that numbers them could not finish.
     */
    private ?TypedSnippetCarriers $carriers = null;

    private ?TypedSnippetCost $cost = null;

    /**
     * The use each copy paragraph stands for, by the paragraph's object id.
     *
     * @var array<int, \MarkupCarve\Carve\Ast\Node\SnippetUse>
     */
    private array $useOf = [];

    private bool $proseRead = false;

    /**
     * A heading among the containers of prose holds a use, so the engine derives its id from the copy.
     */
    private bool $retitled = false;

    /**
     * The headings that hold a use, in document order, by object id.
     *
     * @var array<int, \MarkupCarve\Carve\Ast\Node\Heading>
     */
    private array $retitledHeadings = [];

    /**
     * A use was written as a copy of its definition.
     */
    public bool $expanded = false;

    /**
     * The refused uses were reported up front, so admitted() writes them as their spelling.
     */
    private bool $reportedRefused = false;

    public function __construct(
        private readonly Document $doc,
        private readonly TypedHtmlRenderer $r,
        private readonly TypedInlineRenderer $inline,
        private readonly bool $strict,
    ) {
    }

    /**
     * The registry and the document's own block uses, read at the first use.
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode Lowered test limits, which the engine reads.
     */
    private function registered(): void
    {
        if ($this->registered) {
            return;
        }
        if (Expander::$testLimits !== null) {
            throw new UnsupportedNode();
        }
        $this->registered = true;
        $this->register($this->doc->children);
        $this->readProse();
        if ($this->r->o->roundtrip) {
            $carriers = new TypedSnippetCarriers($this->included);
            $this->carriers = $carriers;
            try {
                $refused = [];
                $this->walkUses($this->doc->children, $refused);
            } catch (UnsupportedNode) {
                $this->carriers = null;
            }
            $this->walkNodes = 0;
            $this->walkCost = 0;
        }
    }

    /**
     * Whether the document defines a snippet, whose copies the engine charges to the budgets before the render.
     */
    public function defines(): bool
    {
        $this->registered();

        return $this->registry !== [];
    }

    /**
     * C2-N-093: when losses are reported, each use the expansion refuses (unresolved, a cycle, past the depth limit) is
     * reported before the render's own losses, in the order the engine's expansion stage meets them: document order,
     * a copy's uses where the copy stands. A tree this walk cannot read, or copies that could reach a budget, are left
     * to the render, which takes the engine path at a refused use.
     */
    public function reportRefused(RenderLog $log): void
    {
        if (!$this->strict || !$log->tracking) {
            return;
        }
        $refused = [];
        try {
            $this->registered();
            $this->walkUses($this->doc->children, $refused);
        } catch (UnsupportedNode) {
            $this->registered = false;
            $this->proseRead = false;
            $this->retitled = false;
            $this->registry = [];
            $this->blockUses = [];
            $this->proseUses = [];
            $this->retitledHeadings = [];

            return;
        }
        foreach ($refused as [$code, $use]) {
            $log->loss($code, 'warning', ['name' => $use->name, 'limit' => Expander::DEPTH], $use->pos?->file, at: $use);
        }
        $this->reportedRefused = true;
    }

    /**
     * Expander::walkNode(): each node's children, then its other lists; a definition is skipped and a use's copy walked
     * where it stands.
     *
     * @param array<object> $nodes
     * @param list<array{0: string, 1: \MarkupCarve\Carve\Ast\Node\SnippetUse}> $refused
     */
    private function walkUses(array $nodes, array &$refused): void
    {
        foreach ($nodes as $node) {
            if ($node instanceof SnippetUse) {
                $this->walkUse($node, $refused);
            } elseif ($node instanceof IncludeNode && $node->children !== null && $this->inline->profile?->degrades($node) === true) {
                // The engine reports the refused uses inside an include its profile degrades only beside another
                // report, so the render meets each refused use itself and takes the engine path there.
                $inside = [];
                $this->walkUses($this->childrenOf($node)[1], $inside);
                if ($inside !== []) {
                    throw new UnsupportedNode();
                }
            } elseif (($node instanceof Div || $node instanceof Admonition || $node instanceof Directive) && $node->title !== null) {
                // childrenOf() gives the title first; the expansion walks the children list first.
                $this->walkUses([...$node->children, ...$node->title], $refused);
            } elseif (!$node instanceof SnippetDefinition) {
                try {
                    $kids = $this->childrenOf($node)[1];
                } catch (UnsupportedNode $unread) {
                    $kids = $this->extensionNodes($node, $unread);
                }
                $this->walkUses($kids, $refused);
            }
        }
    }

    /**
     * Expander::expandUse(): a refused use is recorded with its code; an admitted one walks its definition's content.
     *
     * @param \MarkupCarve\Carve\Ast\Node\SnippetUse $use
     * @param list<array{0: string, 1: \MarkupCarve\Carve\Ast\Node\SnippetUse}> $refused
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    private function walkUse(SnippetUse $use, array &$refused): void
    {
        $def = $this->registry[$use->name] ?? null;
        if ($def === null) {
            $refused[] = ['snippet-unresolved', $use];

            return;
        }
        $code = match (true) {
            isset($this->stack[spl_object_id($def)]) => 'snippet-cycle',
            count($this->stack) + 1 > Expander::DEPTH => 'snippet-depth',
            default => null,
        };
        if ($code !== null) {
            $refused[] = [$code, $use];

            return;
        }
        [$count, $bytes] = $this->costs[spl_object_id($def)] ??= $this->cost()->of($def, $this->retitles(...));
        // At least what admitted() charges: a wrapper per use, its kind and its attributes.
        $this->walkNodes += $count + 1;
        $wrapper = strlen('paragraph') + $this->wrapperBytes($def);
        $this->walkCost += Expander::NODE_COST * ($count + 1) + $bytes + $wrapper;
        if ($this->walkNodes > Expander::NODES || $this->walkCost > $this->inline->spans->derivedRemaining) {
            throw new UnsupportedNode();
        }
        $this->enter($def);
        $this->carriers?->admit($use);
        try {
            $this->walkUses($def->children, $refused);
        } finally {
            unset($this->stack[spl_object_id($def)]);
            $this->carriers?->leave();
        }
    }

    /**
     * The uses of prose and whether a heading holds one, read once.
     */
    private function readProse(): void
    {
        if (!$this->proseRead) {
            $this->proseRead = true;
            $this->prose($this->doc->children);
        }
    }

    /**
     * @param array<object> $nodes
     * @param bool $included The nodes stand in an expanded include.
     */
    private function register(array $nodes, bool $included = false): void
    {
        foreach ($nodes as $node) {
            if ($node instanceof SnippetDefinition) {
                if (!isset($this->registry[$node->name]) && $included) {
                    $this->included[$node->name] = true;
                }
                $this->registry[$node->name] ??= $node;
            } elseif ($node instanceof IncludeNode && $node->children !== null) {
                $this->register($node->children, true);
            } elseif (!$node instanceof InlineContent && !$node instanceof Paragraph) {
                try {
                    $this->register($this->childrenOf($node)[1], $included);
                } catch (UnsupportedNode $refused) {
                    $this->register($this->extensionNodes($node, $refused), $included);
                }
            }
        }
    }

    /**
     * Collects the uses in the paragraphs of the containers of prose and of notes. A use in a caption, a title or a
     * term feeds a number or a label the parse derived without its copy: the engine path's. A heading that holds a use
     * has its id derived again (TypedHeadingIds); a cell paragraph admits its uses while it is written.
     *
     * @param array<object> $blocks
     */
    private function prose(array $blocks): void
    {
        foreach ($blocks as $block) {
            match (true) {
                $block instanceof Paragraph => $block->caption === null ? $this->proseInlines($block->children) : null,
                $block instanceof ListNode, $block instanceof ListItem, $block instanceof DefinitionDescription,
                $block instanceof Div, $block instanceof Admonition, $block instanceof Footnote => $this->prose($block->children),
                $block instanceof BlockQuote && $block->caption === null => $this->prose($block->children),
                $block instanceof DefinitionList => $this->prose(array_filter(
                    $block->children,
                    static fn (object $child): bool => $child instanceof DefinitionDescription,
                )),
                $block instanceof Heading => $this->heading($block),
                $block instanceof IncludeNode => $this->prose($block->children ?? []),
                $block instanceof SnippetUse => $this->blockUses[spl_object_id($block)] = true,
                $this->r->o->headingIds === HeadingIds::Off => null,
                default => $this->headingsIn($block),
            };
        }
    }

    /**
     * Collects the headings that hold a use in a container whose other uses are the engine path's. Without heading ids
     * those headings are the engine path's too, which resolves the references to them.
     */
    private function headingsIn(object $block): void
    {
        if ($block instanceof Heading) {
            $this->heading($block);

            return;
        }
        if ($block instanceof Paragraph || $block instanceof InlineContent || $block instanceof SnippetDefinition) {
            return;
        }
        try {
            $children = $this->childrenOf($block)[1];
        } catch (UnsupportedNode) {
            $children = $block instanceof BlockExtension ? $block->fallback ?? [] : [];
        }
        foreach ($children as $child) {
            $this->headingsIn($child);
        }
    }

    /**
     * A heading's uses wait for its id to be derived again; the body of an inline note in it is prose of the notes.
     */
    private function heading(Heading $heading): void
    {
        if ($this->holds($heading->children, true)) {
            $this->retitle($heading);
        }
        $this->noteBodies($heading->children);
    }

    /**
     * @param array<\MarkupCarve\Carve\Ast\InlineContent> $nodes
     */
    private function noteBodies(array $nodes): void
    {
        foreach ($nodes as $node) {
            if ($node instanceof InlineFootnote) {
                $this->proseInlines($node->children);
            } else {
                $this->noteBodies($this->inline->plain->children($node));
            }
        }
    }

    private function retitle(Heading $heading): void
    {
        $this->retitled = true;
        $this->retitledHeadings[spl_object_id($heading)] = $heading;
    }

    /**
     * Admits the uses of every heading, whose ids a view resolve derived from their copies (TypedViewResolver).
     */
    public function admitHeadings(): void
    {
        $this->readProse();
        foreach ($this->retitledHeadings as $heading) {
            $this->admitIn($heading);
        }
    }

    /**
     * Admits the uses of a heading whose generated id is derived again from their copies.
     */
    public function admitIn(Heading $heading): void
    {
        $this->registered();
        $this->proseInlines($heading->children);
    }

    /**
     * @param array<\MarkupCarve\Carve\Ast\InlineContent> $nodes
     */
    private function proseInlines(array $nodes): void
    {
        foreach ($nodes as $node) {
            if ($node instanceof SnippetUse) {
                $this->proseUses[spl_object_id($node)] = true;
            } elseif ($node instanceof InlineFootnote) {
                $this->proseInlines($node->children);
            } else {
                $this->proseInlines($this->inline->plain->children($node));
            }
        }
    }

    /**
     * C2-N-090: a definition writes nothing at its place; under `roundtrip` a run of them among the document's blocks is
     * a template (TypedSnippetTemplates, C2-H-216).
     */
    public function definition(): null
    {
        return null;
    }

    /**
     * Whether an inline list holds a use, whose copy joins the lines C2-H-069 judges; `$nested` looks inside its nodes.
     *
     * @param array<\MarkupCarve\Carve\Ast\InlineContent> $nodes
     * @param bool $nested
     */
    public function holds(array $nodes, bool $nested = false): bool
    {
        foreach ($nodes as $node) {
            if ($node instanceof SnippetUse || ($nested && $this->holds($this->inline->plain->children($node), true))) {
                return true;
            }
        }

        return false;
    }

    public function retitled(Heading $heading): bool
    {
        return isset($this->retitledHeadings[spl_object_id($heading)]);
    }

    /**
     * Whether a heading holds a use whose copy the engine resolves its id from.
     */
    public function retitles(): bool
    {
        $this->readProse();

        return $this->retitled;
    }

    /**
     * The plain text of a use, which a task's label reads (C2-H-034): that of the copy, or the spelling of a use that is
     * not expanded. Writing the use charges the budgets; the text read here is bounded by them on its own, so a label
     * that would outgrow them takes the engine path, where the expansion pass refuses the uses.
     *
     * @param \MarkupCarve\Carve\Ast\Node\SnippetUse $use
     * @param (\Closure(array<\MarkupCarve\Carve\Ast\InlineContent>): string)|null $of The text of the copy's nodes; their
     *   plain text by default.
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    public function text(SnippetUse $use, ?Closure $of = null): string
    {
        $this->registered();
        $def = $this->registry[$use->name] ?? null;
        if ($def === null || isset($this->stack[spl_object_id($def)]) || count($this->stack) + 1 > Expander::DEPTH) {
            // C2-N-093: a refused use the up-front walk did not report is the engine path's.
            if ($this->strict && !$this->reportedRefused) {
                throw new UnsupportedNode();
            }

            return Syntax::spelling($use->name);
        }
        [$count, $bytes] = $this->costs[spl_object_id($def)] ??= $this->cost()->of($def, $this->retitles(...));
        $this->textNodes += $count;
        $this->textCost += Expander::NODE_COST * $count + $bytes;
        if ($this->textNodes > Expander::NODES || $this->textCost > $this->inline->spans->derivedRemaining) {
            throw new UnsupportedNode();
        }
        $this->enter($def);
        try {
            return $of === null ? $this->inline->plain->of($def->children) : $of($def->children);
        } finally {
            unset($this->stack[spl_object_id($def)]);
        }
    }

    /**
     * The HTML of an inline use; in a line of a line block the engine writes it.
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    public function inline(SnippetUse $use, bool $verse): string
    {
        $this->registered();
        if ($verse || ($this->inline->copies === 0 && !$this->inline->cellText && !isset($this->proseUses[spl_object_id($use)]))) {
            throw new UnsupportedNode();
        }
        $def = $this->admitted($use);
        if ($def === null) {
            return Escape::text(Syntax::spelling($use->name));
        }
        $carriers = $this->r->o->roundtrip ? $this->carriers ?? throw new UnsupportedNode() : null;
        $n = $carriers?->enter($use);
        $this->enter($def);
        $outer = $this->inline->log->typedUse;
        $this->inline->log->typedUse ??= $use;
        $this->inline->copies++;
        try {
            $single = $this->single($def);
            if ($carriers === null || $n === null) {
                return $this->isBare($def) ? $this->inline->inlines($def->children, true) : $this->wrapped($use, $def);
            }
            $html = $single === null ? $this->wrapped($use, $def) : $this->inline->inlines([$single], true);
            // A holder the profile degrades is written as its text, without the carriers.
            if ($this->inline->profile?->allowsInline($single ?? new Span([])) === false) {
                return $html;
            }

            return $carriers->onElement($html, $carriers->attributes($use, $n, true), $single instanceof Link);
        } finally {
            $this->inline->copies--;
            $this->inline->log->typedUse = $outer;
            unset($this->stack[spl_object_id($def)]);
            $carriers?->leave();
        }
    }

    /**
     * The copy in a span with the definition's attributes; the engine's copy stands at the use, so a loss on its
     * wrapper names the use.
     */
    private function wrapped(SnippetUse $use, SnippetDefinition $def): string
    {
        $span = new Span($def->children, attrs: $this->attributes($def), pos: $use->pos, dir: $def->dir, lang: $def->lang);
        $this->inline->log->standIn($span, $use);

        return $this->inline->inlines([$span], true);
    }

    /**
     * C2-H-215: under `roundtrip` the one node of a copy that renders as one element carries the carriers itself.
     */
    private function single(SnippetDefinition $def): ?InlineContent
    {
        if (!$this->r->o->roundtrip || !$this->isBare($def) || count($def->children) !== 1) {
            return null;
        }
        $only = $def->children[0];

        return $this->carriers?->rendersAsOne($only) === true ? $only : null;
    }

    /**
     * The carrier attributes of a copy paragraph under `roundtrip`, or ''.
     */
    public function paragraphCarriers(Paragraph $paragraph): string
    {
        $use = $this->useOf[spl_object_id($paragraph)] ?? null;
        if ($use === null || $this->carriers === null) {
            return '';
        }
        $n = $this->carriers->enter($use);
        $this->carriers->leave();

        return $this->carriers->attributes($use, $n, false);
    }

    /**
     * The number of the innermost copy being written under `roundtrip`, or null.
     */
    public function currentCopy(): ?int
    {
        return $this->carriers?->current();
    }

    /**
     * C2-H-214: the paragraph a block use in a container of prose writes, which the container lays out as the engine
     * lays out the copy its expansion pass put in the use's place: the copy with the definition's attributes, or the
     * use's spelling, at the use's line. Each use is charged once.
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    public function paragraph(SnippetUse $use): Paragraph
    {
        $this->registered();
        $this->readProse();
        if (!isset($this->blockUses[spl_object_id($use)])) {
            throw new UnsupportedNode();
        }
        if (isset($this->paragraphs[spl_object_id($use)])) {
            return $this->paragraphs[spl_object_id($use)];
        }
        $def = $this->admitted($use);
        if ($def === null) {
            return $this->paragraphs[spl_object_id($use)] = new Paragraph([new Text(Syntax::spelling($use->name))], pos: $use->pos);
        }
        $paragraph = new Paragraph($def->children, attrs: $this->attributes($def), pos: $use->pos, dir: $def->dir, lang: $def->lang);
        $this->inline->log->standIn($paragraph, $use);
        $this->copyOf[spl_object_id($paragraph)] = $def;
        $this->useOf[spl_object_id($paragraph)] = $use;

        return $this->paragraphs[spl_object_id($use)] = $paragraph;
    }

    /**
     * Blocks with each block use replaced by the paragraph it writes, which its container lays out as the engine lays out
     * the copy its expansion pass put in the use's place (C2-H-214).
     *
     * @param array<\MarkupCarve\Carve\Ast\BlockContent> $nodes
     *
     * @return array<\MarkupCarve\Carve\Ast\BlockContent>
     */
    public function paragraphs(array $nodes): array
    {
        foreach ($nodes as $at => $node) {
            if ($node instanceof SnippetUse) {
                $nodes[$at] = $this->paragraph($node);
            }
        }

        return $nodes;
    }

    /**
     * The content of a copy paragraph, written inside its definition (C2-N-093), or null for any other paragraph.
     */
    public function copyContent(Paragraph $paragraph): ?string
    {
        return $this->inCopy($paragraph, fn (): string => $this->inline->inlines($paragraph->children));
    }

    /**
     * What `$read` writes for a copy paragraph, read inside its definition, or null for any other paragraph.
     *
     * @param \MarkupCarve\Carve\Ast\Node\Paragraph $paragraph
     * @param \Closure(): string $read
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    public function inCopy(Paragraph $paragraph, Closure $read): ?string
    {
        $def = $this->copyOf[spl_object_id($paragraph)] ?? null;
        if ($def === null) {
            return null;
        }
        $use = $this->useOf[spl_object_id($paragraph)] ?? null;
        $carriers = $this->r->o->roundtrip && $use !== null ? $this->carriers ?? throw new UnsupportedNode() : null;
        $carriers?->enter($use ?? throw new UnsupportedNode());
        $this->enter($def);
        $outer = $this->inline->log->typedUse;
        $this->inline->log->typedUse ??= $use;
        $this->inline->copies++;
        try {
            return $read();
        } finally {
            $this->inline->copies--;
            $this->inline->log->typedUse = $outer;
            unset($this->stack[spl_object_id($def)]);
            $carriers?->leave();
        }
    }

    /**
     * The definition a use expands, charged to the budgets, or null for a use written as its spelling.
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    private function admitted(SnippetUse $use): ?SnippetDefinition
    {
        $def = $this->registry[$use->name] ?? null;
        if ($def === null || isset($this->stack[spl_object_id($def)]) || count($this->stack) + 1 > Expander::DEPTH) {
            // C2-N-093: unresolved, a cycle or past the depth limit, each reported.
            if ($this->strict && !$this->reportedRefused) {
                throw new UnsupportedNode();
            }

            return null;
        }
        [$count, $bytes] = $this->costs[spl_object_id($def)] ??= $this->cost()->of($def, $this->retitles(...));
        // C2-H-214: a block use, or a definition with attributes, wraps its copy; each use pays for its own wrapper.
        $inline = $use->mode !== SnippetMode::Block;
        if (!$inline || !$this->isBare($def) || ($this->r->o->roundtrip && $this->single($def) === null)) {
            $count++;
            $bytes += strlen($inline ? 'span' : 'paragraph') + $this->wrapperBytes($def);
        }
        $this->nodes += $count;
        if ($this->nodes > Expander::NODES) {
            throw new UnsupportedNode();
        }
        $this->inline->spans->spend(Expander::NODE_COST * $count + $bytes);
        $this->expanded = true;

        return $def;
    }

    private function enter(SnippetDefinition $def): void
    {
        $this->stack[spl_object_id($def)] = true;
    }

    private function cost(): TypedSnippetCost
    {
        return $this->cost ??= new TypedSnippetCost($this->inline->plain);
    }

    /**
     * Whether the definition has nothing for the wrapper of a copy to carry (C2-H-214).
     */
    private function isBare(SnippetDefinition $def): bool
    {
        return $def->attrs === null && $def->lang === null && $def->dir === null;
    }

    private function wrapperBytes(SnippetDefinition $def): int
    {
        return $this->cost()->attrsBytes($this->attributes($def)) + strlen($def->lang ?? '') + strlen($def->dir->value ?? '');
    }

    private function attributes(SnippetDefinition $def): ?Attributes
    {
        $attrs = $def->attrs;
        if ($attrs === null) {
            return null;
        }

        return new Attributes(null, $attrs->classes, $attrs->keyValues);
    }
}
