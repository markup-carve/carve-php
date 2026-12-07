<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use MarkupCarve\Carve\Ast\Generated\BlockExtension;
use MarkupCarve\Carve\Ast\Generated\CaptionNumber;
use MarkupCarve\Carve\Ast\Generated\CitationGroup;
use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Generated\FootnoteRef;
use MarkupCarve\Carve\Ast\Generated\Heading;
use MarkupCarve\Carve\Ast\Generated\IncludeNode;
use MarkupCarve\Carve\Ast\Generated\InlineExtension;
use MarkupCarve\Carve\Ast\Generated\InlineFootnote;
use MarkupCarve\Carve\Ast\Generated\LeafExtension;
use MarkupCarve\Carve\Ast\Generated\Math;
use MarkupCarve\Carve\Ast\Generated\SnippetDefinition;
use MarkupCarve\Carve\Ast\Generated\SnippetUse;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Block\TypedParse;
use MarkupCarve\Carve\Export\Typed\TypedMarkdownCopyRefs;
use MarkupCarve\Carve\Export\Typed\TypedMarkdownSnippets;
use MarkupCarve\Carve\Export\Typed\TypedMarkdownTargets;
use MarkupCarve\Carve\Generated\Option\PhpRender;
use MarkupCarve\Carve\Generated\Options as TypedOptions;
use MarkupCarve\Carve\Html\Profile;
use MarkupCarve\Carve\Include\TypedIncludeFallback;
use MarkupCarve\Carve\InputError;
use MarkupCarve\Carve\Json\TreeEncoder;
use MarkupCarve\Carve\Json\TypedSources;
use MarkupCarve\Carve\Options;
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
     * The inline kinds whose copies the engine numbers again over the whole expanded tree.
     *
     * @var list<class-string<\MarkupCarve\Carve\Ast\Node>>
     */
    private const NUMBERED = [FootnoteRef::class, InlineFootnote::class, CitationGroup::class, Math::class, CaptionNumber::class];

    /**
     * @return string|null The view as JSON, or null for the engine path.
     */
    public function of(Document $input, ?TypedOptions $options, ?PhpRender $host): ?string
    {
        $opts = $this->options($options, $host);
        $origin = TypedSources::origin($input);
        if ($origin?->headingIds === null || $opts->headingIds !== $origin->headingIds || !$this->takes($opts) || $opts->symbols !== []) {
            return null;
        }

        // A tree is resolved again: its view has the stages of the resolution alone.
        return $this->tooLong($origin->source, $opts) ? null : $this->json($input->withStages(Resolver::STAGES), $opts, $origin->source);
    }

    /**
     * The view of Carve source: the typed parse with the render options.
     *
     * @throws \MarkupCarve\Carve\InputError C2-H-163: a source past the profile's length bound.
     *
     * @return string|null The view as JSON, or null for the engine path.
     */
    public function ofSource(string $source, ?TypedOptions $options, ?PhpRender $host): ?string
    {
        $opts = $this->options($options, $host);
        if ($this->tooLong($source, $opts)) {
            throw new InputError('the source exceeds the profile byte limit');
        }
        $parse = new TypedParse($opts);
        if (!$this->takes($opts) || !$parse->takes($source)) {
            return null;
        }
        try {
            $tree = $parse->parse($source, true)->tree;
        } catch (TypedIncludeFallback) {
            return null;
        }

        return $this->json($tree, $opts, $source);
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

    private function json(Document $doc, Options $opts, ?string $source): ?string
    {
        // A use is spelled with `{{`: without a shift a source without one is its own view.
        if ($opts->headingShift === 0 && $source !== null && !str_contains($source, '{{')) {
            return TreeEncoder::canonical((new ReadonlyInput(jsonObjects: true))->tree($doc));
        }
        $scan = $this->scan($doc, $opts->headingShift);
        if ($scan === null || ($scan->used && !$this->expandable($scan))) {
            return null;
        }
        $origins = null;
        if ($scan->used) {
            $origins = new TypedViewOrigins();
            $refs = new TypedMarkdownCopyRefs($doc, $opts);
            $snippets = new TypedMarkdownSnippets($doc, $refs);
            $refs->targets = new TypedMarkdownTargets($snippets, $doc);
            $doc = $snippets->expandWithOrigins($doc, $origins);
        }
        $overlay = new TypedViewOverlay($origins);
        // A heading holds no use here, so the expanded tree keeps each heading the walk found.
        foreach ($opts->headingShift === 0 ? [] : $scan->headings as $heading) {
            $overlay->replace($heading, [$heading->withLevel($heading->level + $opts->headingShift)]);
        }
        $input = new ReadonlyInput(jsonObjects: true, overlay: $overlay->isEmpty() ? null : $overlay);

        return TreeEncoder::canonical($input->tree($doc));
    }

    /**
     * One walk of the tree, or null where a heading shift meets an extension's slots, which the engine path shifts.
     */
    private function scan(Document $doc, int $shift): ?TypedViewScan
    {
        $used = false;
        $headings = [];
        $definitions = [];
        foreach ((new NodeWalker($doc))->walk() as $node) {
            if ($node instanceof SnippetUse) {
                $used = true;
            } elseif ($node instanceof Heading) {
                $headings[] = $node;
            } elseif ($node instanceof SnippetDefinition) {
                $definitions[] = $node;
            } elseif ($shift !== 0 && $this->isExtension($node)) {
                return null;
            }
        }

        return new TypedViewScan($used, $headings, $definitions);
    }

    /**
     * Whether the readonly expansion gives the engine's view: no use in a heading (its copy is the text of the
     * generated id) and no definition whose copies take numbers again (notes, citations, equations, captions).
     */
    private function expandable(TypedViewScan $scan): bool
    {
        foreach ($scan->headings as $heading) {
            if ($this->holds($heading, [SnippetUse::class])) {
                return false;
            }
        }
        foreach ($scan->definitions as $definition) {
            if ($this->holds($definition, self::NUMBERED)) {
                return false;
            }
        }

        return true;
    }

    private function isExtension(object $node): bool
    {
        return $node instanceof BlockExtension || $node instanceof LeafExtension || $node instanceof InlineExtension;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Generated\Heading|\MarkupCarve\Carve\Ast\Generated\SnippetDefinition $node
     * @param array<class-string<\MarkupCarve\Carve\Ast\Node>> $kinds
     */
    private function holds(Heading|SnippetDefinition $node, array $kinds): bool
    {
        foreach ((new NodeWalker($node))->walk() as $inner) {
            foreach ($kinds as $kind) {
                if ($inner instanceof $kind) {
                    return true;
                }
            }
        }

        return false;
    }

    private function options(?TypedOptions $options, ?PhpRender $host): Options
    {
        $opts = $options === null
            ? Options::from([], ['parse', 'resolve', 'render'])
            : $options->toInternalFor(['parse', 'resolve', 'render']);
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
