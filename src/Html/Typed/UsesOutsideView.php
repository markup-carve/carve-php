<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\FootnoteRef;
use MarkupCarve\Carve\Ast\Node\Image;
use MarkupCarve\Carve\Ast\Node\IncludeNode;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\Xref;
use MarkupCarve\Carve\Ast\NodeWalker;

/**
 * The references `TypedViewResolver` does not visit, which a lint reports at their source (C2-X-032, C2-W-107).
 *
 * @internal
 */
trait UsesOutsideView
{
    /**
     * Resolves the references outside the visited view of an extension node against the ids and definitions of the
     * resolved view, each in its own file (C2-N-053). They take no note number: a footnote reference keeps the one the
     * parse gave it.
     */
    public function resolveOutsideView(Document $view): void
    {
        $this->uses = [];
        $walker = new NodeWalker($view);
        $pending = [[$view, $this->top]];
        while ($pending !== []) {
            [$node, $this->scope] = array_pop($pending);
            if (!$this->resolution->visited($node)) {
                $this->useOutsideView($node);
            }
            $scope = $this->scope;
            if ($node instanceof IncludeNode && $node->children !== null) {
                $scope = $this->scopes[$node] ??= new TypedViewScope($node->children, $scope);
            }
            foreach (array_reverse($walker->children($node)) as $child) {
                $pending[] = [$child, $scope];
            }
        }
        $this->scope = $this->top;
        $this->references();
        $this->resolution->bothViews = true;
    }

    private function useOutsideView(Node $node): void
    {
        if ($node instanceof Link || $node instanceof Image || $node instanceof Xref) {
            $this->visited[$node] = true;
            $this->uses[] = $node;
            $this->inScope($node);
        } elseif ($node instanceof FootnoteRef && $node->number !== null) {
            $this->visited[$node] = true;
            $this->results[$node] = $node->number;
        }
    }
}
