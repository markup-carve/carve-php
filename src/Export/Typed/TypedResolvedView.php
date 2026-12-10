<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Export\Typed;

use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Generated\IncludeNode;
use MarkupCarve\Carve\Ast\Generated\SnippetUse;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Generated\Option\HeadingIds;
use MarkupCarve\Carve\Html\Typed\TypedResultWriter;
use MarkupCarve\Carve\Html\Typed\TypedViewResolver;
use MarkupCarve\Carve\Html\Typed\UnsupportedNode;
use MarkupCarve\Carve\Json\TypedDepth;
use MarkupCarve\Carve\Options;

/**
 * Engine::resolvedTree() for an export of a readonly tree whose results it cannot take from a parse: the snippet uses
 * expanded (C2-N-091), the view resolved again with the export's options (C2-A-133, C2-A-188) and its results
 * written into the nodes, so the exports read them as they read those of a parse.
 *
 * @internal
 */
final class TypedResolvedView
{
    /**
     * The authored node a finding on each node of the view is located at.
     */
    public TypedStandIns $standIns;

    public readonly Document $document;

    /**
     * @param \MarkupCarve\Carve\Ast\Generated\Document $doc
     * @param \MarkupCarve\Carve\Options $o
     * @param \MarkupCarve\Carve\Generated\Option\HeadingIds|null $parsed The value a parse resolved the tree with.
     * @param bool $export Expand the snippet uses and resolve with the heading ids of the tree's parse, as an export
     *   does (C2-H-022, C2-H-131); the editor bridge keeps the authored uses and resolves with `$o` as given.
     */
    public function __construct(Document $doc, Options $o, ?HeadingIds $parsed = null, bool $export = true)
    {
        $this->standIns = new TypedStandIns();
        $view = $doc;
        if ($this->scan($doc) && $export) {
            $refs = new TypedMarkdownCopyRefs($doc, $o);
            $snippets = new TypedMarkdownSnippets($doc, $refs);
            $refs->targets = new TypedMarkdownTargets($snippets, $doc);
            $view = $snippets->expand($doc);
            $this->standIns = $snippets->standIns();
        }
        $resolve = $o;
        if ($export) {
            $resolve = clone $o;
            $ids = (new TypedExportHeadingIds($o->smartTypography ? $o->quotes : null))->of($doc, $parsed);
            $resolve->parseIds = $ids === null;
            $resolve->headingIds = $ids ?? $o->headingIds;
        }
        $writer = new TypedResultWriter((new TypedViewResolver($resolve, expandUses: $export))->resolve($view));
        $this->document = $writer->document($view);
        if ($this->document !== $view && !$this->standIns->isEmpty()) {
            foreach ($writer->replaced($this->document, $view) as $v => $r) {
                $this->standIns->carry($v, $r);
            }
        }
    }

    /**
     * Whether the tree holds a snippet use.
     *
     * Throws `UnsupportedNode` from the walk for an expanded include, whose definitions resolve per file (C2-N-053),
     * which the readonly resolver does not do.
     */
    private function scan(Document $doc): bool
    {
        $uses = false;
        // C2-A-171: the walk refuses a host's tree past the depth, as the engine path does.
        (new TypedDepth())->visit($doc, static function (Node $node) use (&$uses): void {
            if ($node instanceof IncludeNode && $node->children !== null) {
                throw new UnsupportedNode();
            }
            $uses = $uses || $node instanceof SnippetUse;
        });

        return $uses;
    }
}
