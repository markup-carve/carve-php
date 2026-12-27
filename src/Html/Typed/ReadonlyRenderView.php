<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use MarkupCarve\Carve\Ast\ChildListRewriter;
use MarkupCarve\Carve\Ast\ChildSlot;
use MarkupCarve\Carve\Ast\Enum\DocumentStage;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\CaptionNumber;
use MarkupCarve\Carve\Ast\Node\CitationGroup;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\FootnoteRef;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Node\IncludeNode;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\InlineFootnote;
use MarkupCarve\Carve\Ast\Node\LeafExtension;
use MarkupCarve\Carve\Ast\Node\Math;
use MarkupCarve\Carve\Ast\Node\SnippetDefinition;
use MarkupCarve\Carve\Ast\Node\SnippetUse;
use MarkupCarve\Carve\Ast\Node\Span;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Block\TypedParse;
use MarkupCarve\Carve\CarveInputError;
use MarkupCarve\Carve\CarveRenderError;
use MarkupCarve\Carve\EngineOptions as Options;
use MarkupCarve\Carve\Export\Typed\TypedMarkdownCopyRefs;
use MarkupCarve\Carve\Export\Typed\TypedMarkdownSnippets;
use MarkupCarve\Carve\Export\Typed\TypedMarkdownTargets;
use MarkupCarve\Carve\Extension\SlotCopies;
use MarkupCarve\Carve\Extension\UnresolvedClaim;
use MarkupCarve\Carve\Extension\View\ViewRewrite;
use MarkupCarve\Carve\Generated\OptionsConverter;
use MarkupCarve\Carve\Html\Profile;
use MarkupCarve\Carve\Html\Typed\Diff\TypedDiffView;
use MarkupCarve\Carve\Json\TreeDepth;
use MarkupCarve\Carve\Json\TreeEncoder;
use MarkupCarve\Carve\Json\TreeReader;
use MarkupCarve\Carve\Json\TypedDepth;
use MarkupCarve\Carve\Json\TypedSources;
use MarkupCarve\Carve\Option\PhpRender;
use MarkupCarve\Carve\Options as TypedOptions;
use MarkupCarve\Carve\Resolve\Resolver;
use MarkupCarve\Carve\Writer\ReadonlyInput;

/**
 * C2-T-054: the render view of a `parse()` result or of Carve source, read from readonly nodes. The view is the
 * resolved tree with each snippet use expanded to a copy of its definition that names its origin, or written as its
 * spelling (C2-N-091 to C2-N-094), and the heading shift applied (C2-H-208); expanded includes stay as the parse
 * expanded them. The view shares every node it does not change with the tree.
 *
 * @internal
 */
final class ReadonlyRenderView
{
    /**
     * The snippet expansion of the last view, or null when it expanded no use.
     */
    public ?TypedMarkdownSnippets $expansion = null;

    /**
     * The last view `of()` encoded, before its heading shift.
     */
    public ?Document $encoded = null;

    /**
     * What the marks and references of the last view of a diff resolved to.
     */
    private ?TypedResolution $written = null;

    /**
     * @param \MarkupCarve\Carve\Ast\Node\Document $input
     * @param \MarkupCarve\Carve\Options|null $options
     * @param \MarkupCarve\Carve\Option\PhpRender|null $host
     * @param bool $origins Whether each snippet copy names its origin; the view a document transform gets does not
     *   (C2-X-053).
     *
     * @throws \MarkupCarve\Carve\CarveInputError C2-H-163: the source of a parse past the profile's length bound.
     *
     * @return string|null The view as JSON, or null for the engine path.
     */
    public function of(Document $input, ?TypedOptions $options, ?PhpRender $host, bool $origins = true): ?string
    {
        $opts = $this->options($options, $host);
        // C2-H-215: the view a transform gets carries the roundtrip carriers of its copies, the named view does not.
        $carriers = !$origins && $opts->roundtrip;
        $origin = TypedSources::origin($input);
        if ($origin === null) {
            return $this->unparsed($input, $opts, $origins, $carriers);
        }
        if ($origin->headingIds === null) {
            return null;
        }
        if ($this->tooLong($origin->source, $opts)) {
            throw new CarveInputError($opts->profile, (int)Profile::maxLength($opts->profile));
        }
        if ($opts->headingIds === $origin->headingIds && $opts->symbols === [] && $origin->rendered === null && $this->takes($opts)) {
            $tree = $input->withStages($this->stagesOf($input));
            $json = $this->json($tree, $opts, $origin->source, $origin->snippets, $origins, $carriers);
            if ($json !== null) {
                return $json;
            }
        }

        return $this->unparsed($input, $opts, $origins, $carriers);
    }

    /**
     * The view resolved again on readonly nodes, as the engine resolves a copy of the tree (C2-A-188): the uses
     * expanded, then every result derived again with the render options. This is the view of a tree with no parse
     * behind it (`decodeTree()`, a host's tree), and of a parse the options resolve otherwise or whose copies take
     * results of their own. An expanded include, whose definitions resolve per file (C2-N-053), takes the engine path.
     */
    private function unparsed(Document $doc, Options $opts, bool $named = true, bool $carriers = false): ?string
    {
        $origins = new TypedViewOrigins();
        $resolved = $this->resolvedAgain($doc, $opts, $origins, $carriers);

        return $resolved === null ? null : $this->encoded($resolved, $opts, $named ? $origins : null);
    }

    /**
     * The view `renderDiff` compares (C2-H-219): the tree itself where it is its own view, else resolved again, or null
     * for the engine path. The diff's renderers apply the heading shift, the roundtrip carriers and the extensions.
     *
     * @throws \MarkupCarve\Carve\CarveInputError C2-H-163: the source of a parse past the profile's length bound.
     */
    public function diffView(Document $input, Options $opts): ?TypedDiffView
    {
        if ($this->isOwnView($input, $opts)) {
            return new TypedDiffView($input, new TypedResolution(), false);
        }
        $origin = TypedSources::origin($input);
        if ($origin !== null && $origin->headingIds === null) {
            return null;
        }
        if ($this->tooLong($origin?->source, $opts)) {
            throw new CarveInputError($opts->profile, (int)Profile::maxLength($opts->profile));
        }

        // C2-H-165: a profile that refuses the span of a copy's carriers writes the copy as its text.
        $asText = $opts->roundtrip && !(new TypedProfile($opts->profile))->allowsInline(new Span([]));
        $view = $this->resolvedAgain($input, $opts, null, $asText);

        return $view === null || $this->written === null
            ? null : new TypedDiffView($view, $this->written, $origin->includes ?? true);
    }

    private function resolvedAgain(Document $doc, Options $opts, ?TypedViewOrigins $origins, bool $carriers = false): ?Document
    {
        $files = null;
        try {
            if ($this->scan($doc)) {
                $refs = new TypedMarkdownCopyRefs($doc, $opts);
                $expander = new TypedMarkdownSnippets($doc, $refs);
                $expander->roundtrip = $carriers;
                $refs->targets = new TypedMarkdownTargets($expander, $doc);
                $doc = $origins === null ? $expander->expand($doc) : $expander->expandWithOrigins($doc, $origins);
                $this->expansion = $expander;
                $files = $expander->copyFiles();
                // A use the expansion refuses is a loss, which `strictLosses` refuses at a render (C2-H-130).
                if ($origins === null && $opts->strictLosses && $expander->refused > 0) {
                    throw new CarveRenderError();
                }
            }
            $resolution = (new TypedViewResolver($opts, copyFiles: $files))->resolve($doc);
            $writer = new TypedResultWriter($resolution);
        } catch (UnsupportedNode) {
            return null;
        }
        $resolved = $writer->document($doc);
        $this->written = $origins === null ? $resolution->written($writer->replaced($resolved, $doc)) : null;
        $carriers = $this->expansion?->carriers;
        if ($origins !== null || $carriers !== null) {
            foreach ($writer->replaced($resolved, $doc) as $from => $to) {
                $origins?->carry($from, $to);
                $carriers?->carry($from, $to);
                $this->expansion?->standIns()->carry($from, $to);
            }
        }

        return $resolved->withStages($this->stagesOf($doc));
    }

    /**
     * C2-N-006, C2-A-135: the stages of a tree resolved again, which keeps its expanded includes.
     *
     * @return list<\MarkupCarve\Carve\Ast\Enum\DocumentStage>
     */
    private function stagesOf(Document $doc): array
    {
        return in_array(DocumentStage::IncludeExpansion, $doc->stages ?? [], true)
            ? [DocumentStage::IncludeExpansion, ...Resolver::DOCUMENT_STAGES] : Resolver::DOCUMENT_STAGES;
    }

    /**
     * The kids `HeadingShift::apply()` and the resolve walk: an extension node with a fallback through the one view the
     * render visits (C2-X-032), nothing of a snippet definition (C2-N-090).
     *
     * @return array<object>
     */
    private function walkedKids(Node $node, NodeWalker $walker, TypedExtensionView $view): array
    {
        if ($node instanceof SnippetDefinition) {
            return [];
        }
        if (($node instanceof BlockExtension || $node instanceof InlineExtension) && $node->fallback !== null) {
            return $view->kids($node);
        }

        return $walker->children($node);
    }

    /**
     * Whether the tree holds a snippet use.
     */
    private function scan(Document $doc): bool
    {
        $uses = false;
        // C2-A-171: the walk refuses a host's tree past the depth, as the engine path does.
        (new TypedDepth())->visit($doc, static function (Node $node) use (&$uses): void {
            $uses = $uses || $node instanceof SnippetUse;
        });

        return $uses;
    }

    /**
     * The view of Carve source: the typed parse with the render options.
     *
     * @throws \MarkupCarve\Carve\CarveInputError C2-H-163: a source past the profile's length bound.
     *
     * @return string|null The view as JSON, or null for the engine path.
     */
    public function ofSource(string $source, ?TypedOptions $options, ?PhpRender $host): ?string
    {
        $opts = $this->options($options, $host);
        $max = Profile::maxLength($opts->profile);
        if ($max !== null && strlen($source) > $max) {
            throw new CarveInputError($opts->profile, $max);
        }
        // The claims run on the source as the render's claim pass runs them, with the render's quotes (C2-X-032).
        $parse = new TypedParse(
            $opts,
            renderQuotes: $opts->smartTypography ? $opts->quotes : null,
            claimPositions: true,
            slotCopies: SlotCopies::View,
        );
        $tree = $parse->parse($source, true)->tree;

        // C2-X-032: the parse resolved the fallback; the render resolves the children and slots a renderer claims.
        if ($this->rendersAny($tree, $opts)) {
            return $this->unparsed($tree, $opts);
        }
        if ($this->takes($opts)) {
            return $this->json($tree, $opts, $source, TypedSources::origin($tree)->snippets ?? true) ?? $this->unparsed($tree, $opts);
        }

        return $this->json($tree, $opts, $source, TypedSources::origin($tree)->snippets ?? true) ?? $this->unparsed($tree, $opts);
    }

    /**
     * The view of a source parse with the render options (C2-X-053 hands it to the document transforms): the parse
     * itself unless a snippet use or a heading shift changes it. The view carries no snippet origins.
     *
     * @return \MarkupCarve\Carve\Ast\Node\Document|null Null for the engine path.
     */
    public function ofParsed(Document $tree, Options $opts, string $source): ?Document
    {
        $snippets = $this->expands($tree, $source);
        if ($opts->headingShift === 0 && !$snippets) {
            return $tree;
        }
        if (!$snippets) {
            return $this->shiftedView($tree, $opts);
        }
        $view = $this->takes($opts)
            ? $this->expanded($tree, $opts, new TypedViewOrigins(), $opts->roundtrip)
                ?? $this->resolvedAgain($tree, $opts, new TypedViewOrigins(), $opts->roundtrip)
            : $this->resolvedAgain($tree, $opts, new TypedViewOrigins(), $opts->roundtrip);

        return $view === null || $opts->headingShift === 0 ? $view : $this->shiftedView($view, $opts);
    }

    /**
     * The view of a source parse whose slot copies hold resolve results (`SlotCopies::Resolved`): the children and slots
     * of each extension node keep the state `parse()` leaves them in, and the render resolves again those a renderer
     * claims (C2-X-032), so a source hands over the view its parse does.
     *
     * @return \MarkupCarve\Carve\Ast\Node\Document|null Null for the engine path.
     */
    public function ofResolvedParse(Document $tree, Options $opts, string $source): ?Document
    {
        if ($opts->extensions === []) {
            return $this->ofParsed($tree, $opts, $source);
        }
        $copies = (new ChildListRewriter($this->parseCopies(...)))->document($tree);
        if (!$this->rendersAny($copies, $opts)) {
            return $this->ofParsed($copies, $opts, $source);
        }
        $view = $this->resolvedAgain($copies, $opts, new TypedViewOrigins(), $opts->roundtrip);

        return $view === null || $opts->headingShift === 0 ? $view : $this->shiftedView($view, $opts);
    }

    /**
     * @param list<\MarkupCarve\Carve\Ast\Node> $items
     * @param \MarkupCarve\Carve\Ast\ChildSlot $slot
     *
     * @return list<\MarkupCarve\Carve\Ast\Node>
     */
    private function parseCopies(array $items, ChildSlot $slot): array
    {
        $out = [];
        foreach ($items as $item) {
            // A core inline extension no extension claims has no fallback: its children are its resolved view.
            $copies = ($item instanceof BlockExtension || $item instanceof InlineExtension)
                && $item->fallback !== null && ($item->children !== [] || $item->slots !== null);
            $out[] = $copies
                ? (new ChildListRewriter($this->unresolved(...), [ChildSlot::Fallback], enter: static fn (): bool => false))->rewrite($item)
                : $item;
        }

        return $out;
    }

    /**
     * @param list<\MarkupCarve\Carve\Ast\Node> $items
     * @param \MarkupCarve\Carve\Ast\ChildSlot $slot
     *
     * @return list<\MarkupCarve\Carve\Ast\Node>
     */
    private function unresolved(array $items, ChildSlot $slot): array
    {
        return array_map(static fn (Node $item): Node => (new UnresolvedClaim($item))->view, $items);
    }

    /**
     * Whether a renderer of the options claims an extension node of the tree.
     */
    private function rendersAny(Document $tree, Options $opts): bool
    {
        return $opts->rendered !== [] && (new TypedExtensionView($opts->rendered))->rendersAny($tree);
    }

    /**
     * Whether the view of a source parse expands snippet uses: a use is spelled with `{{`.
     */
    public function expands(Document $tree, string $source): bool
    {
        if (!(TypedSources::origin($tree)->snippets ?? true) || !str_contains($source, '{{')) {
            return false;
        }
        // An include is spelled with `{{` too.
        foreach ((new NodeWalker($tree))->walk() as $node) {
            if ($node instanceof SnippetUse) {
                return true;
            }
        }

        return false;
    }

    /**
     * C2-H-208: the view with every heading one shift up. Under an extension node the shift reaches the headings of the
     * view the render walks (C2-X-032), which the encoded view's overlay applies.
     */
    private function shiftedView(Document $doc, Options $opts): Document
    {
        $shift = $opts->headingShift;
        $extension = false;
        $view = ViewRewrite::document($doc, function (Node $node) use ($shift, &$extension): ?Node {
            if ($node instanceof Heading) {
                return $node->withLevel($node->level + $shift);
            }
            $extension = $extension || $this->isExtension($node);

            return null;
        }, false);

        if (!$extension) {
            return $view;
        }
        $shifted = TreeReader::document($this->encoded($doc, $opts, null), expanded: new TreeDepth($doc));
        // C2-H-215: the decoded copies keep the roundtrip carriers of the nodes they copy.
        $this->expansion?->carriers?->along($doc, $shifted);

        return $shifted;
    }

    private function isExtension(object $node): bool
    {
        return $node instanceof BlockExtension || $node instanceof LeafExtension || $node instanceof InlineExtension;
    }

    /**
     * Whether resolving `$input` again for a render with `$opts` changes nothing, so the tree is its render view.
     */
    public function isOwnView(Document $input, Options $opts): bool
    {
        $origin = TypedSources::origin($input);
        if ($origin?->headingIds === null || $origin->includes) {
            return false;
        }

        return $opts->headingIds === $origin->headingIds && $opts->headingShift === 0 && $this->takes($opts) && $opts->symbols === []
            && !$this->tooLong($origin->source, $opts) && $this->resolved($input, $origin->source);
    }

    /**
     * An extension and a registered renderer decide the view (C2-X-032); both are the engine path's.
     */
    private function takes(Options $opts): bool
    {
        return $opts->extensions === [] && $opts->rendered === [];
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node\Document $doc
     * @param \MarkupCarve\Carve\EngineOptions $opts
     * @param string|null $source
     * @param bool $snippets False when the parse saw no snippet definition or use.
     * @param bool $named Whether each copy names its origin.
     * @param bool $carriers Whether each copy carries its roundtrip carriers (C2-H-215).
     */
    private function json(
        Document $doc,
        Options $opts,
        ?string $source,
        bool $snippets,
        bool $named = true,
        bool $carriers = false,
    ): ?string {
        // A use is spelled with `{{`: without a shift a tree with none is its own view.
        $snippets = $snippets && ($source === null || str_contains($source, '{{'));
        if ($opts->headingShift === 0 && !$snippets) {
            $this->encoded = $doc;

            return TreeEncoder::canonical((new ReadonlyInput(jsonObjects: true))->tree($doc));
        }
        $origins = $snippets ? new TypedViewOrigins() : null;
        if ($origins !== null) {
            $doc = $this->expanded($doc, $opts, $origins, $carriers);
            if ($doc === null) {
                return null;
            }
        }

        return $this->encoded($doc, $opts, $named ? $origins : null);
    }

    /**
     * The view as JSON: the heading shift applied (C2-H-208), each copy with its origin.
     */
    private function encoded(Document $doc, Options $opts, ?TypedViewOrigins $origins): string
    {
        $this->encoded = $doc;
        $overlay = new TypedViewOverlay($origins);
        if ($opts->headingShift !== 0) {
            $this->shift($doc, $opts, $overlay);
        }
        $input = new ReadonlyInput(jsonObjects: true, overlay: $overlay->isEmpty() ? null : $overlay);

        return TreeEncoder::canonical($input->tree($doc));
    }

    /**
     * The tree with each snippet use expanded, or null where the readonly expansion does not give the engine's view.
     */
    private function expanded(Document $doc, Options $opts, TypedViewOrigins $origins, bool $carriers = false): ?Document
    {
        $refs = new TypedMarkdownCopyRefs($doc, $opts);
        $expander = new TypedMarkdownSnippets($doc, $refs);
        $expander->roundtrip = $carriers;
        $refs->targets = new TypedMarkdownTargets($expander, $doc);
        $expanded = $expander->expandWithOrigins($doc, $origins);
        $this->expansion = $expander;

        return $expanded !== $doc && !$this->expandable($expander) ? null : $expanded;
    }

    /**
     * Whether the readonly expansion gives the engine's view: no use in a heading (its copy is the text of the
     * generated id) and no definition whose copies take numbers again (notes, citations, equations, captions).
     */
    private function expandable(TypedMarkdownSnippets $expander): bool
    {
        if ($expander->headingCopies) {
            return false;
        }
        foreach ($expander->definitions() as $definition) {
            foreach ((new NodeWalker($definition))->walk() as $node) {
                if ($this->numbered($node)) {
                    return false;
                }
            }
        }

        return true;
    }

    private function numbered(object $node): bool
    {
        return $node instanceof FootnoteRef || $node instanceof InlineFootnote || $node instanceof CitationGroup
            || $node instanceof Math || $node instanceof CaptionNumber;
    }

    /**
     * C2-H-208: every heading of the view one shift up, as `HeadingShift::apply()` walks it.
     */
    private function shift(Document $doc, Options $opts, TypedViewOverlay $overlay): void
    {
        $walker = new NodeWalker($doc);
        $extensions = new TypedExtensionView($opts->rendered);
        $pending = [$doc];
        while ($pending !== []) {
            $node = array_pop($pending);
            if ($node instanceof Heading) {
                $shifted = $node->withLevel($node->level + $opts->headingShift);
                $overlay->origins?->carry($node, $shifted);
                $overlay->replace($node, [$shifted]);
            }
            foreach ($this->walkedKids($node, $walker, $extensions) as $kid) {
                if ($kid instanceof Node) {
                    $pending[] = $kid;
                }
            }
        }
    }

    private function options(?TypedOptions $options, ?PhpRender $host): Options
    {
        $opts = $options === null
            ? Options::from([], ['parse', 'resolve', 'render'])
            : (new OptionsConverter($options))->toInternalFor(['parse', 'resolve', 'render']);
        $host?->apply($opts);

        return $opts;
    }

    /**
     * C2-H-163: a source past the profile's length bound is the engine path's to refuse.
     */
    private function tooLong(?string $source, Options $opts): bool
    {
        $max = Profile::maxLength($opts->profile);

        return $max !== null && $source !== null && strlen($source) > $max;
    }

    /**
     * Whether the tree holds nothing the render expands: a snippet use (C2-N-091) or an include. Both are spelled
     * with `{{`, so a source without one holds neither.
     */
    private function resolved(Document $doc, ?string $source): bool
    {
        if ($source !== null && !str_contains($source, '{{')) {
            return true;
        }
        foreach ((new NodeWalker($doc))->walk() as $node) {
            if ($node instanceof SnippetUse || $node instanceof IncludeNode) {
                return false;
            }
        }

        return true;
    }
}
