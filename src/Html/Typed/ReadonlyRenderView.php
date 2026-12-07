<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use MarkupCarve\Carve\Ast\Generated\BlockExtension;
use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Generated\Heading;
use MarkupCarve\Carve\Ast\Generated\IncludeNode;
use MarkupCarve\Carve\Ast\Generated\InlineExtension;
use MarkupCarve\Carve\Ast\Generated\LeafExtension;
use MarkupCarve\Carve\Ast\Generated\Paragraph;
use MarkupCarve\Carve\Ast\Generated\SnippetDefinition;
use MarkupCarve\Carve\Ast\Generated\SnippetUse;
use MarkupCarve\Carve\Ast\Generated\Text;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Block\TypedParse;
use MarkupCarve\Carve\Generated\Option\PhpRender;
use MarkupCarve\Carve\Generated\Options as TypedOptions;
use MarkupCarve\Carve\Html\Profile;
use MarkupCarve\Carve\Include\TypedIncludeFallback;
use MarkupCarve\Carve\InputError;
use MarkupCarve\Carve\Json\TreeEncoder;
use MarkupCarve\Carve\Json\TypedSources;
use MarkupCarve\Carve\Options;
use MarkupCarve\Carve\Resolve\Resolver;
use MarkupCarve\Carve\Snippet\Syntax;
use MarkupCarve\Carve\Writer\ReadonlyInput;

/**
 * C2-T-054: the render view of a `parse()` result or of Carve source, read from readonly nodes. The view is the
 * resolved tree with the heading shift applied (C2-H-208) and each snippet use that has no definition written as its
 * spelling (C2-N-093); expanded includes stay as the parse expanded them. The view shares every node it does not
 * change with the tree.
 *
 * @internal
 */
final class ReadonlyRenderView
{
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
        $overlay = $opts->headingShift === 0 && $source !== null && !str_contains($source, '{{')
            ? new TypedViewOverlay() : $this->overlay($doc, $opts->headingShift);
        if ($overlay === null) {
            return null;
        }
        $input = new ReadonlyInput(jsonObjects: true, overlay: $overlay->isEmpty() ? null : $overlay);

        return TreeEncoder::canonical($input->tree($doc));
    }

    /**
     * The nodes the view writes in place of nodes of the tree, or null where the view needs the engine path: a
     * snippet use that a definition expands, a use in a heading, or a heading shift over an extension's slots.
     */
    private function overlay(Document $doc, int $shift): ?TypedViewOverlay
    {
        $overlay = new TypedViewOverlay();
        $defined = false;
        $used = false;
        foreach ((new NodeWalker($doc))->walk() as $node) {
            if ($node instanceof SnippetDefinition) {
                $defined = true;
            } elseif ($node instanceof SnippetUse) {
                $used = true;
                $overlay->replace($node, [$this->spelled($node)]);
            } elseif ($node instanceof Heading && $this->holdsUse($node)) {
                // The spelling of a use is the text its generated id is derived from.
                return null;
            } elseif ($shift !== 0 && $node instanceof Heading) {
                $overlay->replace($node, [$node->withLevel($node->level + $shift)]);
            } elseif ($shift !== 0 && $this->isExtension($node)) {
                return null;
            }
        }

        return $defined && $used ? null : $overlay;
    }

    private function isExtension(object $node): bool
    {
        return $node instanceof BlockExtension || $node instanceof LeafExtension || $node instanceof InlineExtension;
    }

    private function holdsUse(Heading $heading): bool
    {
        foreach ((new NodeWalker($heading))->filter(SnippetUse::class) as $use) {
            return $use instanceof SnippetUse;
        }

        return false;
    }

    /**
     * C2-N-093: a use with no definition is its spelling, in a paragraph of its own for a block use.
     */
    private function spelled(SnippetUse $use): Text|Paragraph
    {
        $text = new Text(Syntax::spelling($use->name), pos: $use->pos);

        return $use->mode === 'block' ? new Paragraph([$text], pos: $use->pos) : $text;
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
