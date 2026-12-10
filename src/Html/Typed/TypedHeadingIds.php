<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Generated\Footnote;
use MarkupCarve\Carve\Ast\Generated\Heading;
use MarkupCarve\Carve\Ast\Generated\IncludeNode;
use MarkupCarve\Carve\Ast\Generated\SnippetDefinition;
use MarkupCarve\Carve\Ast\Generated\SnippetUse;
use MarkupCarve\Carve\Ast\Generated\Table;
use MarkupCarve\Carve\Ast\Generated\Xref;
use MarkupCarve\Carve\Generated\Option\HeadingIds;
use MarkupCarve\Carve\Resolve\Slug;
use WeakMap;

/**
 * The generated heading ids of one render. The engine resolves the ids again on the expanded copies of snippet uses
 * (C2-H-022 to C2-H-024, C2-N-090), so where a heading holds a use, it and any later heading whose slug that takes or
 * frees get an id other than the one the parse gave.
 *
 * @internal
 */
final class TypedHeadingIds
{
    use TypedChildren;

    /**
     * Set only when a heading holds a use.
     *
     * @var \WeakMap<\MarkupCarve\Carve\Ast\Generated\Heading, string>|null
     */
    private ?WeakMap $ids = null;

    /**
     * @var list<\MarkupCarve\Carve\Ast\Generated\Heading>
     */
    private array $headings = [];

    /**
     * The authored ids of the document.
     *
     * @var array<string, true>
     */
    private array $taken = [];

    /**
     * A cross-reference or a note definition: their targets and order come from the ids of the parse.
     */
    private bool $refused = false;

    private ?TypedResolution $resolution = null;

    public function generated(Heading $heading): ?string
    {
        if ($this->resolution !== null) {
            return $this->resolution->headingId($heading);
        }

        return $this->ids === null ? $heading->generatedId : $this->ids[$heading] ?? $heading->generatedId;
    }

    /**
     * The ids of a view a document transform changed, which TypedViewResolver derived again.
     */
    public function resolvedBy(TypedResolution $resolution): void
    {
        $this->resolution = $resolution;
    }

    /**
     * Derives the ids again in document order when a heading holds a use.
     *
     * @param \MarkupCarve\Carve\Ast\Generated\Document $doc
     * @param \MarkupCarve\Carve\Generated\Option\HeadingIds $mode The `headingIds` option.
     * @param \MarkupCarve\Carve\Html\Typed\TypedSnippets $snippets
     * @param \MarkupCarve\Carve\Html\Typed\TypedPlainText $plain Reads a use as the text of its copy.
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    public function derive(Document $doc, HeadingIds $mode, TypedSnippets $snippets, TypedPlainText $plain): void
    {
        if (!$snippets->retitles()) {
            return;
        }
        if ($mode === HeadingIds::Off) {
            // No id is derived; the uses still write their copies in the heading.
            $snippets->admitHeadings();

            return;
        }
        $this->scan($doc->children);
        if ($this->refused) {
            throw new UnsupportedNode();
        }
        $this->ids = new WeakMap();
        $suffix = [];
        foreach ($this->headings as $heading) {
            $snippets->admitIn($heading);
            if ($heading->attrs?->id !== null) {
                continue;
            }
            $slug = Slug::of($plain->of($heading->children), $mode);
            $next = $suffix[$slug] ?? 2;
            $id = $slug;
            while (isset($this->taken[$id])) {
                $id = $slug . '-' . $next++;
            }
            $suffix[$slug] = $next;
            $this->taken[$id] = true;
            $this->ids[$heading] = $id;
        }
    }

    /**
     * Collects the headings in document order and the authored ids of every node, as the parse reserved them.
     *
     * @param array<object> $nodes
     */
    private function scan(array $nodes): void
    {
        foreach ($nodes as $node) {
            if ($node instanceof SnippetUse || $node instanceof SnippetDefinition) {
                // C2-N-092: a copy carries no authored id, and the render resolves no id in a definition.
                continue;
            }
            try {
                [$attrs, $children] = $this->childrenOf($node);
            } catch (UnsupportedNode $refused) {
                [$attrs, $children] = $this->unclaimedChildren($node, $refused);
            }
            if ($node instanceof Heading) {
                $this->headings[] = $node;
            } elseif ($node instanceof Xref || $node instanceof Footnote) {
                $this->refused = true;
            }
            if ($attrs?->id !== null && !$node instanceof IncludeNode) {
                $this->taken[$attrs->id] = true;
            }
            if ($node instanceof Table) {
                $this->scan($node->columns);
            }
            $this->scan($children);
        }
    }
}
