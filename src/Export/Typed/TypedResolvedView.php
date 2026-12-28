<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Export\Typed;

use MarkupCarve\Carve\Ast\DistinctNodes;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\IncludeNode;
use MarkupCarve\Carve\Ast\Node\SnippetUse;
use MarkupCarve\Carve\EngineOptions as Options;
use MarkupCarve\Carve\Export\ExportTarget;
use MarkupCarve\Carve\Html\Typed\TypedCopyFiles;
use MarkupCarve\Carve\Html\Typed\TypedResultWriter;
use MarkupCarve\Carve\Html\Typed\TypedViewResolver;
use MarkupCarve\Carve\Html\Typed\UnsupportedNode;
use MarkupCarve\Carve\Json\TypedDepth;
use MarkupCarve\Carve\Option\HeadingIds;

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
     * The file of each reference in a snippet copy (C2-N-092), null where the document uses no snippet.
     */
    public readonly ?TypedCopyFiles $copyFiles;

    /**
     * @param \MarkupCarve\Carve\Ast\Node\Document $doc
     * @param \MarkupCarve\Carve\EngineOptions $o
     * @param \MarkupCarve\Carve\Option\HeadingIds|null $parsed The value a parse resolved the tree with.
     * @param bool $export Expand the snippet uses and resolve with the heading ids of the tree's parse, as an export
     *   does (C2-H-022, C2-H-131); the editor bridge keeps the authored uses and resolves with `$o` as given.
     * @param \MarkupCarve\Carve\Export\ExportTarget|null $target The target whose exporters may read the view.
     */
    public function __construct(
        Document $doc,
        Options $o,
        ?HeadingIds $parsed = null,
        bool $export = true,
        ?ExportTarget $target = null,
    ) {
        $this->standIns = new TypedStandIns();
        $view = $doc;
        $files = null;
        if ($this->scan($doc) && $export) {
            $refs = new TypedMarkdownCopyRefs($doc, $o);
            $snippets = new TypedMarkdownSnippets($doc, $refs);
            $refs->targets = new TypedMarkdownTargets($snippets, $doc);
            $view = $snippets->expand($doc);
            $this->standIns = $snippets->standIns();
            $files = $snippets->copyFiles();
        }
        $resolve = $o;
        if ($export) {
            $resolve = clone $o;
            // An export writes the fallback of an extension node, whatever renders it, unless the node has an exporter
            // for the target, which reads the view of the renderer (C2-X-032).
            $resolve->rendered = $target === null ? [] : (new TypedExporters($o, $target))->rendered();
            $kept = new TypedExportHeadingIds($o->smartTypography ? $o->quotes : null);
            $ids = $kept->of($doc, $parsed);
            $resolve->missingIds = $kept->missing;
            $resolve->parseIds = $ids === null;
            $resolve->headingIds = $ids ?? $o->headingIds;
        }
        $resolver = new TypedViewResolver($resolve, expandUses: $export, copyFiles: $files, export: $export, captions: $export);
        try {
            $resolution = $resolver->resolve($view);
        } catch (UnsupportedNode $shared) {
            // A host tree may hold one node object twice; results go by identity, so each place gets its own copy.
            $distinct = (new DistinctNodes())->of($view);
            if ($distinct === $view) {
                throw $shared;
            }
            $view = $distinct;
            $resolution = $resolver->resolve($view);
        }
        if ($export && $view->extensions !== null) {
            // The Markdown export reads the rows and the caption of a list table, which its fallback does not hold.
            $resolver->resolveOutsideView($view);
        }
        $writer = new TypedResultWriter($resolution);
        $written = $writer->document($view);
        $this->document = $export ? (new TypedExportColumns())->of($written) : $written;
        $this->copyFiles = $files;
        if ($this->document !== $view && !$this->standIns->isEmpty()) {
            foreach ($writer->replaced($this->document, $view) as $v => $r) {
                $this->standIns->carry($v, $r);
                $files?->carry($v, $r);
                if ($v instanceof IncludeNode && $r instanceof IncludeNode) {
                    $files?->rebuilt($v, $r);
                }
            }
        }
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
}
