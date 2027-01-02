<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed\Diff;

use Closure;
use InvalidArgumentException;
use MarkupCarve\Carve\Ast\BlockContent;
use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Admonition;
use MarkupCarve\Carve\Ast\Node\BlockQuote;
use MarkupCarve\Carve\Ast\Node\Caption;
use MarkupCarve\Carve\Ast\Node\CellParagraph;
use MarkupCarve\Carve\Ast\Node\DefinitionList;
use MarkupCarve\Carve\Ast\Node\Delete;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Emphasis;
use MarkupCarve\Carve\Ast\Node\Footnote;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Node\Highlight;
use MarkupCarve\Carve\Ast\Node\InlineFootnote;
use MarkupCarve\Carve\Ast\Node\Insert;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\ListNode;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\SmallCaps;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\Span;
use MarkupCarve\Carve\Ast\Node\Strike;
use MarkupCarve\Carve\Ast\Node\Strong;
use MarkupCarve\Carve\Ast\Node\Subscript;
use MarkupCarve\Carve\Ast\Node\Superscript;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\Node\Underline;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\CarveRenderError;
use MarkupCarve\Carve\Html\Escape;
use MarkupCarve\Carve\Html\OpaqueHtml;
use MarkupCarve\Carve\Html\Typed\TypedHtmlRenderer;
use MarkupCarve\Carve\Html\Typed\TypedNotes;
use MarkupCarve\Carve\Html\Typed\TypedRenderLosses;
use MarkupCarve\Carve\Html\Typed\UnsupportedNode;
use MarkupCarve\Carve\Option\RenderProfile;

/**
 * C2-H-219 to C2-H-222 on readonly nodes: one diff of two trees that are their own render views. A fragment is the
 * node with the definitions of its tree, rendered by the readonly renderer; the old tree's fragments use the old-only
 * options. `render()` gives null where the readonly renderer gives up, for the engine path.
 *
 * @internal
 */
final class TypedDiffRenderer
{
    private DiffMarkup $markup;

    private DiffNodeKeys $keys;

    /**
     * @var \MarkupCarve\Carve\Html\Typed\Diff\DiffAlignment<\MarkupCarve\Carve\Ast\Node>
     */
    private DiffAlignment $nodes;

    private DiffInlineAlignment $inlines;

    /**
     * @var \MarkupCarve\Carve\Html\Typed\Diff\DiffAlignment<string>
     */
    private DiffAlignment $tokens;

    private DiffStructures $structures;

    private FragmentDefinitions $oldDefinitions;

    private FragmentDefinitions $nextDefinitions;

    /**
     * @var \MarkupCarve\Carve\Html\Typed\Diff\LinkNoteMarks|null Set while the text of a changed link renders.
     */
    private ?LinkNoteMarks $linkNotes = null;

    private ?DefinitionRuns $runs = null;

    private ?DiffNotes $notes = null;

    /**
     * @var array<int, \MarkupCarve\Carve\Html\Typed\TypedHtmlRenderer> The renderers without heading sections, old first.
     */
    private array $inner = [];

    /**
     * @var array<int, string>
     */
    private array $oldIds = [];

    /**
     * @param \MarkupCarve\Carve\Ast\Node\Document $old
     * @param \MarkupCarve\Carve\Ast\Node\Document $next
     * @param \MarkupCarve\Carve\Html\Typed\TypedHtmlRenderer $oldHtml The renderer with the old-only options.
     * @param \MarkupCarve\Carve\Html\Typed\TypedHtmlRenderer $nextHtml
     * @param \MarkupCarve\Carve\Html\Typed\Diff\DiffMarkup $markup
     * @param \MarkupCarve\Carve\Html\Typed\Diff\TypedDiffView $oldView The view `$old` is the profile form of; its
     *   cross-reference targets, which a degraded heading or caption no longer holds.
     * @param \MarkupCarve\Carve\Html\Typed\Diff\TypedDiffView $nextView The same for `$next`.
     */
    public function __construct(
        private readonly Document $old,
        private readonly Document $next,
        private readonly TypedHtmlRenderer $oldHtml,
        private readonly TypedHtmlRenderer $nextHtml,
        DiffMarkup $markup,
        private readonly TypedDiffView $oldView,
        private readonly TypedDiffView $nextView,
    ) {
        $this->markup = $markup;
        $profiled = $nextHtml->o->profile !== RenderProfile::Full;
        $this->keys = new DiffNodeKeys(joinsTexts: $profiled, placesIncludes: true);
        $keys = $this->keys;
        $this->nodes = new DiffAlignment($keys->identity(...), $keys->compatible(...));
        $this->inlines = new DiffInlineAlignment($this->nodes, $profiled);
        $this->tokens = new DiffAlignment(static fn (string $token): string => $token);
        $this->structures = new DiffStructures($this, $markup, $this->nodes, $this->nextHtml->visible(...));
        $this->oldDefinitions = new FragmentDefinitions($old);
        $this->nextDefinitions = new FragmentDefinitions($next);
    }

    public function render(): ?string
    {
        try {
            if ($this->keys->equalInFiles($this->old, $this->next)) {
                return (new OpaqueHtml())->show($this->documentHtml($this->nextHtml, $this->next, $this->nextView));
            }
            $this->oldTitleIds();
            $this->notes = $this->diffNotes();
            $this->runs = new DefinitionRuns($this->next);
            $html = $this->documentSteps($this->old->children, $this->next->children);
            $notes = $this->notes->behind();
            if ($notes !== '') {
                $html .= ($html === '' ? '' : "\n") . $notes;
            }

            return $this->markup->reconcile($html, $this->documentHtml($this->nextHtml, $this->next, $this->nextView));
        } catch (UnsupportedNode) {
            return null;
        }
    }

    private function oldTitleIds(): void
    {
        $admonitions = iterator_to_array((new NodeWalker($this->old))->filter(Admonition::class));
        if ($admonitions === []) {
            return;
        }
        $notes = new TypedNotes($this->old, resolution: $this->oldView->resolution);
        $ids = [];
        foreach ($admonitions as $node) {
            if (!$node instanceof Admonition) {
                continue;
            }
            $id = $notes->titleId($node);
            if ($id !== null) {
                $ids[spl_object_id($node)] = $id;
            }
        }
        $this->oldHtml->diffTitleIds($ids);
        $this->oldIds = $ids;
    }

    /**
     * A node alone with the definitions of its tree, rendered without the notes; an old-only fragment is inert.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param bool $deleted Old-only: the old tree's definitions and the old-only options.
     * @param bool $oldLive The old tree's definitions with the after options.
     * @param bool $inner A block inside an item or description: a heading there has no section wrapper.
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    public function fragment(Node $node, bool $deleted = false, bool $oldLive = false, bool $inner = false): string
    {
        if (!$node instanceof BlockContent) {
            throw new UnsupportedNode();
        }
        // A note definition writes nothing in place; its note is in the section DiffNotes compares.
        if ($node instanceof Footnote) {
            return '';
        }
        $doc = $deleted || $oldLive ? $this->old : $this->next;
        $view = $deleted || $oldLive ? $this->oldView : $this->nextView;
        $definitions = ($deleted || $oldLive ? $this->oldDefinitions : $this->nextDefinitions)->for($node);
        $renderer = $this->renderer($deleted, $inner);
        // A definition beside the node is there for its references; the place of its run writes its template.
        $renderer->isFragment = true;
        try {
            $html = $this->documentHtml($renderer, $doc->withChildren([$node, ...$definitions]), $view);
        } finally {
            $renderer->isFragment = false;
        }

        return $deleted ? $this->markup->inert($html) : $html;
    }

    private function renderer(bool $deleted, bool $inner): TypedHtmlRenderer
    {
        $renderer = $deleted ? $this->oldHtml : $this->nextHtml;
        if (!$inner || !$renderer->o->sections) {
            return $renderer;
        }
        if (!isset($this->inner[(int)$deleted])) {
            $options = clone $renderer->o;
            $options->sections = false;
            $this->inner[(int)$deleted] = new TypedHtmlRenderer($options);
            $this->inner[(int)$deleted]->taskLabels->share($renderer->taskLabels);
            if ($deleted) {
                $this->inner[1]->diffTitleIds($this->oldIds);
            }
        }

        return $this->inner[(int)$deleted];
    }

    /**
     * The children of a node, the blocks of an expanded include in its place.
     *
     * @return list<\MarkupCarve\Carve\Ast\Node>|null
     */
    public function children(Node $node): ?array
    {
        // Generated nodes hold public properties only, so the cast keys them by name.
        $children = ((array)$node)['children'] ?? null;
        if (!is_array($children)) {
            return null;
        }
        $out = [];
        foreach ((new IncludedBlocks())->of(array_values($children)) as $child) {
            if (!$child instanceof Node) {
                return null;
            }
            $out[] = $child;
        }

        return $out;
    }

    /**
     * C2-H-221: paired inline children.
     *
     * @param list<\MarkupCarve\Carve\Ast\Node|\MarkupCarve\Carve\Ast\InlineContent> $a
     * @param list<\MarkupCarve\Carve\Ast\Node|\MarkupCarve\Carve\Ast\InlineContent> $b
     */
    public function inlineSteps(array $a, array $b): string
    {
        $out = '';
        foreach ($this->inlines->align($this->nodeList($a), $this->nodeList($b)) as $step) {
            $out .= match ($step->kind) {
                DiffStepKind::Old => $this->markedInline(DiffStepKind::Old, $step->old),
                DiffStepKind::New => $this->markedInline(DiffStepKind::New, $step->next),
                DiffStepKind::Pair => $this->pairedInline($this->node($step->old), $this->node($step->next)),
                DiffStepKind::Same => $this->sameInline($step),
            };
        }

        return $out;
    }

    /**
     * C2-H-220: paired block children, one per line.
     *
     * @param list<\MarkupCarve\Carve\Ast\Node|\MarkupCarve\Carve\Ast\BlockContent> $a
     * @param list<\MarkupCarve\Carve\Ast\Node|\MarkupCarve\Carve\Ast\BlockContent> $b
     * @param bool $inner Blocks inside an item, description or quote: a heading there has no section wrapper.
     */
    public function blockSteps(array $a, array $b, bool $inner = false): string
    {
        $out = [];
        foreach ($this->nodes->align($this->nodeList($a), $this->nodeList($b)) as $step) {
            $html = $this->blockStep($step, $inner);
            if ($html !== '') {
                $out[] = $html;
            }
        }

        return implode("\n", $out);
    }

    /**
     * The nodes to align, the blocks of an expanded include in its place as the render writes them.
     *
     * @param list<\MarkupCarve\Carve\Ast\Node|\MarkupCarve\Carve\Ast\BlockContent|\MarkupCarve\Carve\Ast\InlineContent> $items
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     *
     * @return list<\MarkupCarve\Carve\Ast\Node>
     */
    private function nodeList(array $items): array
    {
        $out = [];
        foreach ((new IncludedBlocks())->of($items) as $item) {
            $out[] = $item instanceof Node ? $item : throw new UnsupportedNode();
        }

        return $out;
    }

    public function node(Node|string|null $item): Node
    {
        return $item instanceof Node ? $item : throw new UnsupportedNode();
    }

    /**
     * @throws \MarkupCarve\Carve\CarveRenderError C2-H-130: a fragment with a loss under `strictLosses`, as `render()`.
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    private function documentHtml(TypedHtmlRenderer $renderer, Document $doc, TypedDiffView $view): string
    {
        $out = $renderer->renderLogged(
            $doc,
            $view->includes,
            resolution: $view->resolution,
            targets: $view->document,
            copyCarriers: $view->carriers,
        )
            ?? throw new UnsupportedNode();
        if ((new TypedRenderLosses($renderer->o, []))->fail($out->losses)) {
            throw new CarveRenderError();
        }

        return $out->html;
    }

    private function sameInline(DiffStep $step): string
    {
        $before = $this->inlineHtml($step->old, true);
        $after = $this->inlineHtml($step->next);
        $live = $before;
        if ($this->oldOnlyOptions() && !($this->alike($before->html, $after->html) && $this->alike($before->notes, $after->notes))) {
            $live = $this->inlineHtml($step->old, false, true);
        }
        if ($this->alike($live->notes, $after->notes)) {
            $this->linkNotes?->add(DiffStepKind::Same, $after->notes);
        } else {
            $this->linkNotes?->add(DiffStepKind::Old, $before->notes);
            $this->linkNotes?->add(DiffStepKind::New, $after->notes);
        }

        return $this->alike($live->html, $after->html) ? $after->html
            : $this->markup->mark(DiffStepKind::Old, $before->html) . $this->markup->mark(DiffStepKind::New, $after->html);
    }

    /**
     * The old-only options (C2-H-222) change what an equal node writes.
     */
    private function oldOnlyOptions(): bool
    {
        $o = $this->nextHtml->o;

        return $o->rawHtml || $o->roundtrip || $o->sourceLines || $o->typedCodeBlockRenderer !== null;
    }

    private function alike(string $before, string $after): bool
    {
        return $this->markup->inert($before) === $this->markup->inert($after);
    }

    private function markedInline(DiffStepKind $kind, Node|string|null $item): string
    {
        $inline = $this->inlineHtml($item, $kind === DiffStepKind::Old);
        $this->linkNotes?->add($kind, $inline->notes);

        return $this->markup->mark($kind, $inline->html);
    }

    private function inlineHtml(Node|string|null $item, bool $deleted = false, bool $oldLive = false): InlineHtml
    {
        $node = $this->node($item);
        if ($node instanceof SoftBreak) {
            return new InlineHtml($this->nextHtml->softBreak());
        }
        if ($node instanceof Text) {
            return new InlineHtml(Escape::text($node->value));
        }
        if (!$node instanceof InlineContent) {
            throw new UnsupportedNode();
        }

        $inline = $this->linkNotes === null ? $node : new Link([$node], LinkNoteMarks::HREF);
        $html = $this->markup->paragraphText($this->fragment(new Paragraph([$inline]), $deleted, $oldLive));

        return $this->linkNotes?->split($html) ?? new InlineHtml($html);
    }

    /**
     * C2-H-219: whether a pair is no change, whatever differs in its nodes: under a profile, a pair it writes the same.
     *
     * @param \Closure(): string $live The old side with the after options.
     * @param string $before The old side with the old-only options.
     * @param string $after
     */
    public function writesSame(Closure $live, string $before, string $after): bool
    {
        if ($this->nextHtml->o->profile === RenderProfile::Full) {
            return false;
        }

        return $this->alike($this->oldOnlyOptions() ? $live() : $before, $after);
    }

    private function textDiff(string $old, string $next): string
    {
        $out = '';
        $removed = '';
        $added = '';
        foreach ($this->tokens->align($this->markup->tokens($old), $this->markup->tokens($next)) as $step) {
            if ($step->kind === DiffStepKind::Same) {
                $out .= $this->markup->mark(DiffStepKind::Old, $removed) . $this->markup->mark(DiffStepKind::New, $added);
                $removed = $added = '';
                $out .= $this->token($step->next);
            } elseif ($step->kind === DiffStepKind::Old) {
                $removed .= $this->token($step->old);
            } else {
                $added .= $this->token($step->next);
            }
        }

        return $out . $this->markup->mark(DiffStepKind::Old, $removed) . $this->markup->mark(DiffStepKind::New, $added);
    }

    /**
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    private function token(Node|string|null $token): string
    {
        return is_string($token) ? Escape::text($token) : throw new UnsupportedNode();
    }

    private function pairedInline(Node $a, Node $b): string
    {
        if ($a instanceof Text && $b instanceof Text) {
            return $this->textDiff($a->value, $b->value);
        }
        // Its body stands in the endnotes; its place writes a note mark alone.
        if ($a instanceof InlineFootnote && $b instanceof InlineFootnote) {
            return $this->sameInline(new DiffStep(DiffStepKind::Same, $a, $b));
        }
        $left = $this->children($a);
        $right = $this->children($b);
        if ($left === null || $right === null || !$this->keys->sameBesideChildren($a, $b)) {
            return $this->markedInline(DiffStepKind::Old, $a) . $this->markedInline(DiffStepKind::New, $b);
        }
        if ($a instanceof Link && $b instanceof Link) {
            return $this->pairedLink($a, $b);
        }

        return $this->markup->withInside($this->shell($b), $this->inlineSteps($left, $right));
    }

    /**
     * The render of a paired node for its tags. A plain wrapper stands around a text there: its whole content again at
     * each level would cost the square of the nesting.
     */
    private function shell(Node $node): string
    {
        $wraps = $node instanceof Emphasis || $node instanceof Strong || $node instanceof Underline
            || $node instanceof Strike || $node instanceof Highlight || $node instanceof Superscript
            || $node instanceof Subscript || $node instanceof Insert || $node instanceof Delete
            || $node instanceof SmallCaps || $node instanceof Span || $node instanceof Link;
        if ($wraps) {
            $around = $node->withChildren([new Text('x')]);
            $this->nextView->resolution->standIn($around, $node);
            $this->nextView->carriers?->carry($node, $around);
            $html = $this->inlineHtml($around)->html;
            if (str_starts_with($html, $node instanceof Link ? '<a ' : '<')) {
                return $html;
            }
        }

        return $this->inlineHtml($node)->html;
    }

    /**
     * C2-H-081, C2-H-088: link text holds no anchor, neither that of a link nor that of a note.
     */
    private function pairedLink(Link $a, Link $b): string
    {
        $outer = $this->linkNotes;
        $this->linkNotes = null;
        $html = $this->shell($b);
        $this->linkNotes = $outer;
        if (!str_starts_with($html, '<a ')) {
            return $this->plainLink($a, $b, $outer === null ? $html : $this->inlineHtml($b)->html);
        }
        if ($outer !== null) {
            return $this->inlineSteps($a->children, $b->children);
        }
        $notes = $this->linkNotes = new LinkNoteMarks($this->markup);
        $text = $this->inlineSteps($a->children, $b->children);
        $this->linkNotes = null;

        return substr($html, 0, (int)strpos($html, '>') + 1) . $text . '</a>' . $notes->html();
    }

    /**
     * A link that writes no anchor: a refused one writes its text alone, an unresolved reference its source.
     */
    private function plainLink(Link $a, Link $b, string $html): string
    {
        $text = '';
        foreach ($this->nodeList($b->children) as $child) {
            $text .= $this->inlineHtml($child)->html;
        }

        return $html === $text ? $this->inlineSteps($a->children, $b->children)
            : $this->markedInline(DiffStepKind::Old, $a) . $this->markedInline(DiffStepKind::New, $b);
    }

    /**
     * C2-H-005, C2-H-009: the document's blocks inside the heading sections of the after tree.
     *
     * @param list<\MarkupCarve\Carve\Ast\BlockContent> $a
     * @param list<\MarkupCarve\Carve\Ast\BlockContent> $b
     */
    private function documentSteps(array $a, array $b): string
    {
        $steps = $this->nodes->align($this->nodeList($a), $this->nodeList($b));
        if (!$this->nextHtml->o->sections) {
            return implode("\n", array_filter(array_map($this->documentStep(...), $steps), static fn (string $x): bool => $x !== ''));
        }
        $sections = new DiffSections($this->markup);
        foreach ($steps as $step) {
            if ($this->appendHeadingStep($step, $sections)) {
                continue;
            }
            $html = $this->documentStep($step);
            if ($html !== '') {
                $sections->add($html);
            }
        }

        return $sections->close();
    }

    /**
     * Open the after tree's heading section and mark a newly inserted heading inside it.
     */
    private function appendHeadingStep(DiffStep $step, DiffSections $sections): bool
    {
        $next = $step->next;
        if (!$next instanceof Heading) {
            return false;
        }
        $html = $step->kind === DiffStepKind::New ? $this->fragment($next) : $this->blockStep($step);
        $line = strpos($html, "\n");
        $last = strrpos($html, "\n");
        if ($line === false || $last === false || !str_ends_with($html, '</section>')) {
            return false;
        }
        $sections->open(substr($html, 0, $line), $next->level);
        $heading = substr($html, $line + 1, $last - $line - 1);
        $heading = $this->markup->indent($heading, -1);
        if ($step->kind === DiffStepKind::New) {
            $heading = $this->markup->mark(DiffStepKind::New, $heading, true);
        }
        $sections->add($heading);

        return true;
    }

    private function diffNotes(): DiffNotes
    {
        $after = $this->notesHtml($this->nextHtml, $this->next, $this->nextView);
        // C2-H-156: a title id counts the titles of the whole document, so the old section takes those of the after one.
        $old = (new TypedNotes($this->old, resolution: $this->oldView->resolution))->sectionTitles();
        $next = (new TypedNotes($this->next, resolution: $this->nextView->resolution))->sectionTitles();
        $this->nextHtml->diffTitleIds(count($old) === count($next) ? array_combine(array_keys($old), $next) : []);
        $live = $this->notesHtml($this->nextHtml, $this->old, $this->oldView);
        $this->nextHtml->diffTitleIds([]);

        return new DiffNotes(
            $this,
            $this->markup,
            $live,
            fn (): string => $this->markup->inert($this->notesHtml($this->oldHtml, $this->old, $this->oldView)),
            $after,
            $this->old,
            $this->next,
        );
    }

    /**
     * The notes section of a document, moved out of the heading sections around it, or the empty string.
     */
    private function notesHtml(TypedHtmlRenderer $renderer, Document $doc, TypedDiffView $view): string
    {
        $renderer->notesSection = ['', 0];
        $this->documentHtml($renderer, $doc, $view);
        [$html, $depth] = $renderer->notesSection;

        return $this->markup->indent($html, -$depth);
    }

    /**
     * C2-H-222: the blocks of a directive that stands on one side only, as its render writes them before the notes.
     *
     * @param list<\MarkupCarve\Carve\Ast\BlockContent> $children
     * @param bool $deleted
     */
    public function placedBlocks(array $children, bool $deleted): string
    {
        $out = [];
        foreach ($this->nodeList($children) as $child) {
            $html = $this->fragment($child, $deleted, inner: true);
            if ($html !== '') {
                $out[] = $html;
            }
        }

        return implode("\n", $out);
    }

    private function documentStep(DiffStep $step): string
    {
        $run = $this->runs?->at($step->next);
        if ($run === null) {
            return $this->notes?->at($step) ?? $this->blockStep($step);
        }
        $this->nextHtml->startsTree = $step->next === ($this->next->children[0] ?? null);
        $html = $run === [] ? '' : $this->documentHtml($this->nextHtml, $this->next->withChildren($run), $this->nextView);
        $this->nextHtml->startsTree = true;

        return $step->kind === DiffStepKind::Same ? $html : $this->markup->mark(DiffStepKind::New, $html, true);
    }

    public function blockStep(DiffStep $step, bool $inner = false): string
    {
        if ($step->kind === DiffStepKind::Old) {
            return $this->markup->mark(DiffStepKind::Old, $this->fragment($this->node($step->old), true, inner: $inner), true);
        }
        if ($step->kind === DiffStepKind::New) {
            return $this->markup->mark(DiffStepKind::New, $this->fragment($this->node($step->next), inner: $inner), true);
        }
        $old = $this->node($step->old);
        $next = $this->node($step->next);
        $before = $this->fragment($old, true, inner: $inner);
        $after = $this->fragment($next, inner: $inner);
        if ($step->kind === DiffStepKind::Same && $this->markup->inert($before) === $this->markup->inert($after)) {
            return $after;
        }
        $oldLive = $step->kind === DiffStepKind::Same ? $this->markup->inert($this->fragment($old, false, true, $inner)) : null;
        $live = fn (): string => $this->fragment($old, false, true, $inner);
        if ($oldLive === $this->markup->inert($after) || $this->writesSame($live, $before, $after)) {
            return $after;
        }
        try {
            return $this->pairedBlock($old, $next, $before, $after);
        } catch (InvalidArgumentException) {
            // A fragment the generated classes refuse, such as a lone description, is the engine path's.
            throw new UnsupportedNode();
        }
    }

    private function pairedBlock(Node $old, Node $next, string $before, string $after): string
    {
        // A table or description list that nests its own kind on either side is replaced as a whole.
        if ($this->nestsItsKind($old, $next)) {
            return $this->markup->replaced($before, $after);
        }
        $left = $this->children($old);
        if ($next instanceof Paragraph || $next instanceof Heading || $next instanceof CellParagraph) {
            // C2-H-019: a paragraph that writes nothing has no element for the marks.
            if ($left === null || $after === '') {
                return $this->markup->replaced($before, $after);
            }
            if (str_starts_with($after, '<figure') || str_starts_with($after, '<img')) {
                // A lone image has no text to mark inline, so a change to its inlines replaces the block.
                return $this->sameNodes($left, $this->children($next) ?? []) && $this->markup->sameImage($before, $after)
                    ? $this->captionDiff($after, $old, $next, $before) : $this->markup->replaced($before, $after);
            }

            return $this->captionDiff($this->markup->replaceText($after, $this->inlineSteps($left, $next->children)), $old, $next, $before);
        }

        return match (true) {
            $next instanceof BlockQuote && $old instanceof BlockQuote
                => $this->captionDiff($this->structures->quote($old, $next, $after), $old, $next, $before),
            $next instanceof ListNode && $old instanceof ListNode => $this->structures->list($old, $next, $after),
            $next instanceof Table && $old instanceof Table
                => $this->captionDiff($this->structures->table($old, $next, $before, $after), $old, $next, $before),
            $next instanceof DefinitionList && $old instanceof DefinitionList => $this->structures->definitions($old, $next, $after),
            default => $this->markup->replaced($before, $after),
        };
    }

    /**
     * The marked text of two containers that hold one paragraph each, or null where those are compared as blocks: a
     * caption stands outside the text, and so do changed attributes, which no mark in the text would show.
     *
     * @param list<\MarkupCarve\Carve\Ast\Node|\MarkupCarve\Carve\Ast\BlockContent> $a
     * @param list<\MarkupCarve\Carve\Ast\Node|\MarkupCarve\Carve\Ast\BlockContent> $b
     */
    public function loneText(array $a, array $b): ?string
    {
        [$a, $b] = [$this->nodeList($a), $this->nodeList($b)];
        [$old, $next] = [$a[0] ?? null, $b[0] ?? null];
        if (count($a) !== 1 || count($b) !== 1 || !$old instanceof Paragraph || !$next instanceof Paragraph) {
            return null;
        }
        if ($old->caption !== null || $next->caption !== null) {
            return null;
        }
        // An image or equation alone writes no element that would hold the attributes.
        $own = $old->attrs ?? $next->attrs ?? $old->lang ?? $next->lang ?? $old->dir ?? $next->dir;
        if (($old->role ?? $next->role) !== null && $own !== null) {
            return null;
        }
        $text = $this->inlineSteps($old->children, $next->children);

        return $this->markup->hasMarks($text) || $this->keys->sameBesideChildren($old, $next) ? $text : null;
    }

    /**
     * @param list<\MarkupCarve\Carve\Ast\Node> $a
     * @param list<\MarkupCarve\Carve\Ast\Node> $b
     */
    public function sameNodes(array $a, array $b): bool
    {
        if (count($a) !== count($b)) {
            return false;
        }
        foreach ($a as $i => $node) {
            if (!$this->keys->equal($node, $b[$i])) {
                return false;
            }
        }

        return true;
    }

    private function nestsItsKind(Node $old, Node $next): bool
    {
        $kind = match (true) {
            $next instanceof Table => Table::class,
            $next instanceof DefinitionList => DefinitionList::class,
            default => null,
        };

        return $kind !== null && ($this->holds($old, $kind) || $this->holds($next, $kind));
    }

    /**
     * Whether a child list below `$node`, at any depth, holds a node of `$kind`.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param class-string<\MarkupCarve\Carve\Ast\Node> $kind
     */
    private function holds(Node $node, string $kind): bool
    {
        foreach ($this->children($node) ?? [] as $child) {
            if ($child instanceof $kind || $this->holds($child, $kind)) {
                return true;
            }
        }

        return false;
    }

    private function captionDiff(string $html, Node $old, Node $next, string $before): string
    {
        $a = $this->captionOf($old);
        $b = $this->captionOf($next);
        $found = $a === null || $b === null ? null : DiffTable::captionIn($html, $next instanceof Table);
        if ($a === null || $b === null || $found === null) {
            return $html;
        }
        [$start, $end] = $found;
        $table = $next instanceof Table;
        $isSame = fn (string $was): bool => DiffTable::sameCaption($this->markup->inert($was), $this->markup->inert($html), $table);
        [$a, $b] = [$this->captionBlocks($a), $this->captionBlocks($b)];
        if ($this->sameNodes($a, $b) && ($isSame($before) || $isSame($this->fragment($old, false, true)))) {
            return $html;
        }
        [$left, $right] = [$this->captionInlines($a), $this->captionInlines($b)];
        if ($left !== null && $right !== null) {
            $content = $this->inlineSteps($left, $right);
        } else {
            [$from, $to] = DiffTable::captionIn($before, $old instanceof Table) ?? [0, 0];
            $content = $this->markup->mark(DiffStepKind::Old, substr($before, $from, $to - $from))
                . $this->markup->mark(DiffStepKind::New, substr($html, $start, $end - $start));
        }

        return substr($html, 0, $start) . $content . substr($html, $end);
    }

    private function captionOf(Node $node): ?Caption
    {
        return $node instanceof Paragraph || $node instanceof BlockQuote || $node instanceof Table ? $node->caption : null;
    }

    /**
     * The written blocks of a caption. An expanded include is one block here, as the render lays it out.
     *
     * @return list<\MarkupCarve\Carve\Ast\Node>
     */
    private function captionBlocks(Caption $caption): array
    {
        $blocks = [];
        foreach ($caption->children as $block) {
            if ($block instanceof Node && $this->nextHtml->visible($block)) {
                $blocks[] = $block;
            }
        }

        return $blocks;
    }

    /**
     * The text of a caption that writes one paragraph; null for other blocks.
     *
     * @param list<\MarkupCarve\Carve\Ast\Node> $blocks
     *
     * @return list<\MarkupCarve\Carve\Ast\Node>|null
     */
    private function captionInlines(array $blocks): ?array
    {
        $first = count($blocks) === 1 ? $blocks[0] : null;

        return $first instanceof Paragraph && $first->caption === null ? $this->children($first) : null;
    }
}
