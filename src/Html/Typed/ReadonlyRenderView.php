<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Generated\IncludeNode;
use MarkupCarve\Carve\Ast\Generated\SnippetUse;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Generated\Option\PhpRender;
use MarkupCarve\Carve\Generated\Options as TypedOptions;
use MarkupCarve\Carve\Html\Profile;
use MarkupCarve\Carve\Json\TreeEncoder;
use MarkupCarve\Carve\Json\TypedSources;
use MarkupCarve\Carve\Options;
use MarkupCarve\Carve\Writer\ReadonlyInput;

/**
 * C2-T-054: the render view of an unchanged `parse()` result, read from its readonly nodes. With no snippet use, no
 * include, no heading shift, no extension and the heading ids it was resolved with, resolving it again for the render
 * changes nothing, so the view is the tree.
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
        $opts = $options === null
            ? Options::from([], ['parse', 'resolve', 'render'])
            : $options->toInternalFor(['parse', 'resolve', 'render']);
        $host?->apply($opts);

        return $this->isOwnView($input, $opts)
            ? TreeEncoder::canonical((new ReadonlyInput(jsonObjects: true))->tree($input))
            : null;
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

        return $opts->headingIds === $origin->headingIds && $opts->headingShift === 0 && $opts->extensions === []
            && $opts->rendered === [] && !$this->tooLong($origin->source, $opts) && $this->resolved($input, $origin->source);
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
