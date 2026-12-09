<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use MarkupCarve\Carve\Ast\Generated\Abbreviation;
use MarkupCarve\Carve\Ast\Generated\BlockExtension;
use MarkupCarve\Carve\Ast\Generated\CaptionNumber;
use MarkupCarve\Carve\Ast\Generated\CitationGroup;
use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Generated\FootnoteRef;
use MarkupCarve\Carve\Ast\Generated\Heading;
use MarkupCarve\Carve\Ast\Generated\Image;
use MarkupCarve\Carve\Ast\Generated\IncludeNode;
use MarkupCarve\Carve\Ast\Generated\InlineExtension;
use MarkupCarve\Carve\Ast\Generated\InlineFootnote;
use MarkupCarve\Carve\Ast\Generated\LeafExtension;
use MarkupCarve\Carve\Ast\Generated\Link;
use MarkupCarve\Carve\Ast\Generated\Math;
use MarkupCarve\Carve\Ast\Generated\SnippetDefinition;
use MarkupCarve\Carve\Ast\Generated\SnippetUse;
use MarkupCarve\Carve\Ast\Generated\Xref;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Block\TypedParse;
use MarkupCarve\Carve\CarveInputError;
use MarkupCarve\Carve\Export\Typed\TypedMarkdownCopyRefs;
use MarkupCarve\Carve\Export\Typed\TypedMarkdownSnippets;
use MarkupCarve\Carve\Export\Typed\TypedMarkdownTargets;
use MarkupCarve\Carve\Extension\SlotCopies;
use MarkupCarve\Carve\Extension\TypedClaimFallback;
use MarkupCarve\Carve\Extension\View\ViewRewrite;
use MarkupCarve\Carve\Generated\Option\PhpRender;
use MarkupCarve\Carve\Generated\Options as TypedOptions;
use MarkupCarve\Carve\Generated\OptionsConverter;
use MarkupCarve\Carve\Html\Profile;
use MarkupCarve\Carve\Include\TypedIncludeFallback;
use MarkupCarve\Carve\Json\TreeEncoder;
use MarkupCarve\Carve\Json\TypedSources;
use MarkupCarve\Carve\Options;
use MarkupCarve\Carve\Resolve\Resolver;
use MarkupCarve\Carve\Writer\ReadonlyInput;
use WeakMap;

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
     * @throws \MarkupCarve\Carve\CarveInputError C2-H-163: the source of a parse past the profile's length bound.
     *
     * @return string|null The view as JSON, or null for the engine path.
     */
    public function of(Document $input, ?TypedOptions $options, ?PhpRender $host): ?string
    {
        $opts = $this->options($options, $host);
        $origin = TypedSources::origin($input);
        if ($origin === null) {
            return $this->unparsed($input, $opts);
        }
        if ($origin->headingIds === null) {
            return null;
        }
        if ($this->tooLong($origin->source, $opts)) {
            throw new CarveInputError($opts->profile, (int)Profile::maxLength($opts->profile));
        }
        if ($opts->headingIds === $origin->headingIds && $opts->symbols === [] && $origin->rendered === null && $this->takes($opts)) {
            // A tree is resolved again: its view has the stages of the resolution alone.
            $json = $this->json($input->withStages(Resolver::DOCUMENT_STAGES), $opts, $origin->source, $origin->snippets);
            if ($json !== null) {
                return $json;
            }
        }

        return $this->unparsed($input, $opts);
    }

    /**
     * The view resolved again on readonly nodes, as the engine resolves a copy of the tree (C2-A-188): the uses
     * expanded, then every result derived again with the render options. This is the view of a tree with no parse
     * behind it (`decodeTree()`, a host's tree), and of a parse the options resolve otherwise or whose copies take
     * results of their own. An expanded include, whose definitions resolve per file (C2-N-053), takes the engine path.
     */
    private function unparsed(Document $doc, Options $opts): ?string
    {
        $origins = new TypedViewOrigins();
        $resolved = $this->resolvedAgain($doc, $opts, $origins);

        return $resolved === null ? null : $this->encoded($resolved, $opts, $origins);
    }

    /**
     * The view `renderDiff` compares (C2-H-219): the tree itself where it is its own view, else resolved again, or null
     * for the engine path. A heading shift, an extension and roundtrip carriers are the engine path's.
     *
     * @throws \MarkupCarve\Carve\CarveInputError C2-H-163: the source of a parse past the profile's length bound.
     */
    public function diffView(Document $input, Options $opts): ?Document
    {
        if ($this->isOwnView($input, $opts)) {
            return $input;
        }
        $origin = TypedSources::origin($input);
        $engine = $opts->headingShift !== 0 || $opts->roundtrip || !$this->takes($opts);
        if ($engine || $origin !== null && $origin->headingIds === null) {
            return null;
        }
        if ($this->tooLong($origin?->source, $opts)) {
            throw new CarveInputError($opts->profile, (int)Profile::maxLength($opts->profile));
        }

        return $this->resolvedAgain($input, $opts, null);
    }

    private function resolvedAgain(Document $doc, Options $opts, ?TypedViewOrigins $origins, bool $carriers = false): ?Document
    {
        try {
            if ($this->scan($doc)) {
                $refs = new TypedMarkdownCopyRefs($doc, $opts);
                $expander = new TypedMarkdownSnippets($doc, $refs);
                $expander->roundtrip = $carriers;
                $refs->targets = new TypedMarkdownTargets($expander, $doc);
                $doc = $origins === null ? $expander->expand($doc) : $expander->expandWithOrigins($doc, $origins);
                // A use the expansion refuses is a loss, which `strictLosses` refuses at a render (C2-H-130).
                if ($origins === null && $opts->strictLosses && $expander->refused > 0) {
                    return null;
                }
            }
            $writer = new TypedResultWriter((new TypedViewResolver($opts))->resolve($doc));
        } catch (UnsupportedNode) {
            return null;
        }
        $resolved = $writer->document($doc);
        if ($origins !== null) {
            foreach ($writer->replaced($resolved, $doc) as $from => $to) {
                $origins->carry($from, $to);
            }
        }

        return $resolved->withStages(Resolver::DOCUMENT_STAGES);
    }

    /**
     * Whether the claim pass left one node both where the render's walk reaches it and where it does not (C2-X-032):
     * the engine holds the two as copies its resolve tells apart, the typed parse as one.
     */
    private function splitShared(Document $doc, Options $opts): bool
    {
        $walker = new NodeWalker($doc);
        $view = new TypedExtensionView($opts->rendered);
        /** @var \WeakMap<\MarkupCarve\Carve\Ast\Node, bool> $walked */
        $walked = new WeakMap();
        $pending = [[$doc, true]];
        while ($pending !== []) {
            [$node, $in] = array_pop($pending);
            if (isset($walked[$node])) {
                if ($walked[$node] !== $in && $this->holdsResults($node)) {
                    return true;
                }

                continue;
            }
            $walked[$node] = $in;
            $reached = new WeakMap();
            foreach ($in ? $this->walkedKids($node, $walker, $view) : [] as $kid) {
                $reached[$kid] = true;
            }
            foreach ($walker->children($node) as $kid) {
                $pending[] = [$kid, isset($reached[$kid])];
            }
        }

        return false;
    }

    /**
     * Whether the resolve writes a result into a node of `$node` (TypedResultWriter).
     */
    private function holdsResults(Node $node): bool
    {
        foreach ((new NodeWalker($node))->walk() as $kid) {
            if (
                $kid instanceof Heading || $this->numbered($kid) || $kid instanceof Xref || $kid instanceof Abbreviation
                || ($kid instanceof Link || $kid instanceof Image) && $kid->key !== null
            ) {
                return true;
            }
        }

        return false;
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
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode An expanded include.
     */
    private function scan(Document $doc): bool
    {
        $uses = false;
        foreach ((new NodeWalker($doc))->walk() as $node) {
            if ($node instanceof IncludeNode && $node->children !== null) {
                throw new UnsupportedNode();
            }
            $uses = $uses || $node instanceof SnippetUse;
        }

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
        // The claims run on the source as the render's claim pass runs them, with the render's quotes (C2-X-032). The
        // view comes before the document transforms (C2-X-053), so a registered one does not run.
        $parse = new TypedParse(
            $opts,
            claimQuotes: $opts->smartTypography ? $opts->quotes : null,
            claimPositions: true,
            slotCopies: SlotCopies::Resolved,
            transformsRun: true,
        );
        if (!$parse->takes($source) && !$parse->takesClaimed($source)) {
            return null;
        }
        try {
            $tree = $parse->parse($source, true)->tree;
        } catch (TypedIncludeFallback|TypedClaimFallback) {
            return null;
        }

        if ($this->takes($opts)) {
            return $this->json($tree, $opts, $source, TypedSources::origin($tree)->snippets ?? true) ?? $this->unparsed($tree, $opts);
        }

        if ($this->splitShared($tree, $opts)) {
            return null;
        }

        return $this->json($tree, $opts, $source, TypedSources::origin($tree)->snippets ?? true) ?? $this->unparsed($tree, $opts);
    }

    /**
     * The view of a source parse with the render options (C2-X-053 hands it to the document transforms): the parse
     * itself unless a snippet use or a heading shift changes it. The view carries no snippet origins.
     *
     * @return \MarkupCarve\Carve\Ast\Generated\Document|null Null for the engine path.
     */
    public function ofParsed(Document $tree, Options $opts, string $source): ?Document
    {
        $snippets = (TypedSources::origin($tree)->snippets ?? true) && str_contains($source, '{{');
        if ($opts->headingShift === 0 && !$snippets) {
            return $tree;
        }
        if (!$this->takes($opts)) {
            return null;
        }
        $view = $snippets
            ? $this->expanded($tree, $opts, new TypedViewOrigins(), $opts->roundtrip)
                ?? $this->resolvedAgain($tree, $opts, new TypedViewOrigins(), $opts->roundtrip)
            : $tree;

        return $view === null || $opts->headingShift === 0 ? $view : $this->shiftedView($view, $opts->headingShift);
    }

    /**
     * C2-H-208: the view with every heading one shift up, or null where a heading shift meets an extension's slots.
     */
    private function shiftedView(Document $doc, int $shift): ?Document
    {
        $extension = false;
        $view = ViewRewrite::document($doc, function (Node $node) use ($shift, &$extension): ?Node {
            if ($node instanceof Heading) {
                return $node->withLevel($node->level + $shift);
            }
            $extension = $extension || $this->isExtension($node);

            return null;
        }, false);

        return $extension ? null : $view;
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
     * @param \MarkupCarve\Carve\Ast\Generated\Document $doc
     * @param \MarkupCarve\Carve\Options $opts
     * @param string|null $source
     * @param bool $snippets False when the parse saw no snippet definition or use.
     */
    private function json(Document $doc, Options $opts, ?string $source, bool $snippets): ?string
    {
        // A use is spelled with `{{`: without a shift a tree with none is its own view.
        $snippets = $snippets && ($source === null || str_contains($source, '{{'));
        if ($opts->headingShift === 0 && !$snippets) {
            return TreeEncoder::canonical((new ReadonlyInput(jsonObjects: true))->tree($doc));
        }
        $origins = $snippets ? new TypedViewOrigins() : null;
        if ($origins !== null) {
            $doc = $this->expanded($doc, $opts, $origins);
            if ($doc === null) {
                return null;
            }
        }

        return $this->encoded($doc, $opts, $origins);
    }

    /**
     * The view as JSON: the heading shift applied (C2-H-208), each copy with its origin.
     */
    private function encoded(Document $doc, Options $opts, ?TypedViewOrigins $origins): string
    {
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
