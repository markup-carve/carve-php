<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use Closure;
use MarkupCarve\Carve\Ast\Enum\SnippetMode;
use MarkupCarve\Carve\Ast\Generated\Abbreviation;
use MarkupCarve\Carve\Ast\Generated\Admonition;
use MarkupCarve\Carve\Ast\Generated\Autolink;
use MarkupCarve\Carve\Ast\Generated\BlockQuote;
use MarkupCarve\Carve\Ast\Generated\Code;
use MarkupCarve\Carve\Ast\Generated\DefinitionDescription;
use MarkupCarve\Carve\Ast\Generated\DefinitionList;
use MarkupCarve\Carve\Ast\Generated\Delete;
use MarkupCarve\Carve\Ast\Generated\Directive;
use MarkupCarve\Carve\Ast\Generated\Div;
use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Generated\Emphasis;
use MarkupCarve\Carve\Ast\Generated\Footnote;
use MarkupCarve\Carve\Ast\Generated\HardBreak;
use MarkupCarve\Carve\Ast\Generated\Heading;
use MarkupCarve\Carve\Ast\Generated\Highlight;
use MarkupCarve\Carve\Ast\Generated\IncludeNode;
use MarkupCarve\Carve\Ast\Generated\InlineFootnote;
use MarkupCarve\Carve\Ast\Generated\Insert;
use MarkupCarve\Carve\Ast\Generated\Link;
use MarkupCarve\Carve\Ast\Generated\ListItem;
use MarkupCarve\Carve\Ast\Generated\ListNode;
use MarkupCarve\Carve\Ast\Generated\Math;
use MarkupCarve\Carve\Ast\Generated\Mention;
use MarkupCarve\Carve\Ast\Generated\NonBreakingSpace;
use MarkupCarve\Carve\Ast\Generated\Paragraph;
use MarkupCarve\Carve\Ast\Generated\SmallCaps;
use MarkupCarve\Carve\Ast\Generated\SmartPunctuation;
use MarkupCarve\Carve\Ast\Generated\SnippetDefinition;
use MarkupCarve\Carve\Ast\Generated\SnippetUse;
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
use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Html\Escape;
use MarkupCarve\Carve\Html\RenderLog;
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
     * @var array<string, \MarkupCarve\Carve\Ast\Generated\SnippetDefinition>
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
     * @var array<int, \MarkupCarve\Carve\Ast\Generated\Paragraph>
     */
    private array $paragraphs = [];

    /**
     * The definition of each copy paragraph, by the paragraph's object id.
     *
     * @var array<int, \MarkupCarve\Carve\Ast\Generated\SnippetDefinition>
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

    private bool $proseRead = false;

    /**
     * A heading among the containers of prose holds a use, so the engine derives its id from the copy.
     */
    private bool $retitled = false;

    /**
     * The headings that hold a use, in document order.
     *
     * @var list<\MarkupCarve\Carve\Ast\Generated\Heading>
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
     * @param list<array{0: string, 1: \MarkupCarve\Carve\Ast\Generated\SnippetUse}> $refused
     */
    private function walkUses(array $nodes, array &$refused): void
    {
        foreach ($nodes as $node) {
            if ($node instanceof SnippetUse) {
                $this->walkUse($node, $refused);
            } elseif ($node instanceof IncludeNode && $this->inline->profile?->degrades($node) === true) {
                // The engine reports the refused uses inside an include its profile degrades only beside another
                // report, so the render meets each refused use itself and takes the engine path there.
                $inside = [];
                $this->walkUses($node->children ?? [], $inside);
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
     * @param \MarkupCarve\Carve\Ast\Generated\SnippetUse $use
     * @param list<array{0: string, 1: \MarkupCarve\Carve\Ast\Generated\SnippetUse}> $refused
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
        [$count, $bytes] = $this->costs[spl_object_id($def)] ??= $this->cost($def);
        // At least what admitted() charges: a wrapper per use, its kind and its attributes.
        $this->walkNodes += $count + 1;
        $this->walkCost += Expander::NODE_COST * ($count + 1) + $bytes + strlen('paragraph') + $this->attrsBytes($this->attributes($def));
        if ($this->walkNodes > Expander::NODES || $this->walkCost > $this->inline->spans->derivedRemaining) {
            throw new UnsupportedNode();
        }
        $this->enter($def);
        try {
            $this->walkUses($def->children, $refused);
        } finally {
            unset($this->stack[spl_object_id($def)]);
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
     */
    private function register(array $nodes): void
    {
        foreach ($nodes as $node) {
            if ($node instanceof SnippetDefinition) {
                $this->registry[$node->name] ??= $node;
            } elseif ($node instanceof IncludeNode && $node->children !== null) {
                $this->register($node->children);
            } elseif (!$node instanceof InlineContent && !$node instanceof Paragraph) {
                try {
                    $this->register($this->childrenOf($node)[1]);
                } catch (UnsupportedNode $refused) {
                    $this->register($this->extensionNodes($node, $refused));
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
                $block instanceof BlockQuote => $block->caption === null ? $this->prose($block->children) : null,
                $block instanceof DefinitionList => $this->prose(array_filter(
                    $block->children,
                    static fn (object $child): bool => $child instanceof DefinitionDescription,
                )),
                $block instanceof Heading => $this->heading($block),
                $block instanceof IncludeNode => $this->prose($block->children ?? []),
                $block instanceof SnippetUse => $this->blockUses[spl_object_id($block)] = true,
                default => null,
            };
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
        $this->retitledHeadings[] = $heading;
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
     * C2-N-090: a definition writes nothing at its place; under `roundtrip` a run of them is a template the engine
     * writes (C2-H-216).
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    public function definition(): null
    {
        if ($this->r->o->roundtrip) {
            throw new UnsupportedNode();
        }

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
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    public function text(SnippetUse $use): string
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
        [$count, $bytes] = $this->costs[spl_object_id($def)] ??= $this->cost($def);
        $this->textNodes += $count;
        $this->textCost += Expander::NODE_COST * $count + $bytes;
        if ($this->textNodes > Expander::NODES || $this->textCost > $this->inline->spans->derivedRemaining) {
            throw new UnsupportedNode();
        }
        $this->enter($def);
        try {
            return $this->inline->plain->of($def->children);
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
        $this->enter($def);
        $this->inline->copies++;
        try {
            if ($def->attrs === null) {
                return $this->inline->inlines($def->children, true);
            }
            $span = new Span($def->children, attrs: $this->attributes($def), pos: $use->pos);
            // The engine's copy stands at the use, so a loss on its wrapper names the use.
            $this->inline->log->standIn($span, $use);

            return $this->inline->inlines([$span], true);
        } finally {
            $this->inline->copies--;
            unset($this->stack[spl_object_id($def)]);
        }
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
        $paragraph = new Paragraph($def->children, attrs: $this->attributes($def), pos: $use->pos);
        $this->inline->log->standIn($paragraph, $use);
        $this->copyOf[spl_object_id($paragraph)] = $def;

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
     * @param \MarkupCarve\Carve\Ast\Generated\Paragraph $paragraph
     * @param \Closure(): string $read
     */
    public function inCopy(Paragraph $paragraph, Closure $read): ?string
    {
        $def = $this->copyOf[spl_object_id($paragraph)] ?? null;
        if ($def === null) {
            return null;
        }
        $this->enter($def);
        $this->inline->copies++;
        try {
            return $read();
        } finally {
            $this->inline->copies--;
            unset($this->stack[spl_object_id($def)]);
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
        [$count, $bytes] = $this->costs[spl_object_id($def)] ??= $this->cost($def);
        // C2-H-214: a block use, or a definition with attributes, wraps its copy; each use pays for its own wrapper.
        $inline = $use->mode !== SnippetMode::Block;
        if (!$inline || $def->attrs !== null) {
            $count++;
            $bytes += strlen($inline ? 'span' : 'paragraph') + $this->attrsBytes($this->attributes($def));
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

    private function attributes(SnippetDefinition $def): ?Attributes
    {
        $attrs = $def->attrs;
        if ($attrs === null) {
            return null;
        }

        return new Attributes(null, $attrs->classes, $attrs->keyValues);
    }

    /**
     * C2-N-094: the node count and the bytes of the copy of a definition's content, at least what the engine counts:
     * each node, its kind and its strings.
     *
     * @return array{0: int, 1: int}
     */
    private function cost(SnippetDefinition $def): array
    {
        $count = 0;
        $bytes = 0;
        $pending = $def->children;
        while ($pending !== []) {
            $node = array_pop($pending);
            $count++;
            $bytes += strlen($node->type()->value) + $this->strings($node) + $this->common($node);
            array_push($pending, ...$this->inline->plain->children($node));
        }

        return [$count, $bytes];
    }

    /**
     * The string fields of a node a copy may hold.
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    private function strings(InlineContent $node): int
    {
        if ($node instanceof Link) {
            // C2-N-092: a copy of a reference use drops its target and resolves again, against the expanded headings
            // too, which differ from the parse's where a heading holds a use: the engine path's.
            if ($node->key !== null && $this->retitles()) {
                throw new UnsupportedNode();
            }
            $target = $node->key === null ? strlen($node->href ?? '') + strlen($node->tooltip ?? '') : strlen($node->key);

            return $target + strlen($node->targetKind->value ?? '') + strlen($node->namespace ?? '') + strlen($node->refForm->value ?? '');
        }

        return match (true) {
            $node instanceof Text, $node instanceof Code => strlen($node->value),
            $node instanceof Math => strlen($node->value) + strlen($node->numberPrefix ?? ''),
            $node instanceof SmartPunctuation => strlen($node->kind->value) + strlen($node->source) + strlen($node->glyph),
            default => $this->namedStrings($node),
        };
    }

    /**
     * The string fields of the kinds that name or point somewhere; the kinds without strings count none.
     */
    private function namedStrings(InlineContent $node): int
    {
        return match (true) {
            $node instanceof Autolink => strlen($node->href) + strlen($node->text ?? ''),
            $node instanceof Abbreviation => strlen($node->key) + strlen($node->namespace) + strlen($node->expansion ?? ''),
            $node instanceof Mention => strlen($node->target) + strlen($node->kind) + strlen($node->label ?? ''),
            $node instanceof Tag, $node instanceof Symbol => strlen($node->name),
            $node instanceof SnippetUse => strlen($node->name) + strlen($node->mode->value),
            default => 0,
        };
    }

    /**
     * The attributes, the language and the direction of a node a copy may hold; annotation data takes the engine path.
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    private function common(InlineContent $node): int
    {
        if ($node instanceof SnippetUse) {
            return $node->data === null ? 0 : throw new UnsupportedNode();
        }
        if (
            !$node instanceof Text && !$node instanceof Code && !$node instanceof Math && !$node instanceof SmartPunctuation
            && !$node instanceof Link && !$node instanceof Autolink && !$node instanceof Abbreviation
            && !$node instanceof Mention && !$node instanceof Tag && !$node instanceof Symbol && !$node instanceof SoftBreak
            && !$node instanceof HardBreak && !$node instanceof NonBreakingSpace && !$node instanceof Emphasis
            && !$node instanceof Strong && !$node instanceof Delete && !$node instanceof Insert && !$node instanceof Highlight
            && !$node instanceof Strike && !$node instanceof Subscript && !$node instanceof Superscript
            && !$node instanceof Underline && !$node instanceof Span && !$node instanceof SmallCaps
        ) {
            throw new UnsupportedNode();
        }
        if ($node->data !== null || $node->metadata !== null) {
            throw new UnsupportedNode();
        }

        return $this->attrsBytes($node->attrs) + strlen($node->lang ?? '') + strlen($node->dir->value ?? '');
    }

    private function attrsBytes(?Attributes $attrs): int
    {
        $bytes = strlen($attrs->id ?? '');
        foreach ($attrs->classes ?? [] as $class) {
            $bytes += strlen($class);
        }
        foreach ($attrs->keyValues ?? [] as [$key, $value]) {
            $bytes += strlen($key) + strlen($value);
        }

        return $bytes;
    }
}
