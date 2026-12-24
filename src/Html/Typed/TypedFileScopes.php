<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Directive;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Image;
use MarkupCarve\Carve\Ast\Node\IncludeNode;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Json\TypedSources;
use WeakMap;

/**
 * C2-N-054: the definitions that a link, an image or a directive of a tree looks up first, those of the file it stands in.
 *
 * @internal
 */
final class TypedFileScopes
{
    private readonly TypedViewScope $top;

    /**
     * The scope of each such node whose file is not the document's, null until a lookup asks for it.
     *
     * @var \WeakMap<\MarkupCarve\Carve\Ast\Node, \MarkupCarve\Carve\Html\Typed\TypedViewScope>|null
     */
    private ?WeakMap $scopes = null;

    private readonly bool $includes;

    /**
     * @param \MarkupCarve\Carve\Ast\Node\Document $doc
     * @param bool $includes False when the tree holds no expanded include, which saves the walk.
     */
    public function __construct(private readonly Document $doc, bool $includes = true)
    {
        $this->top = new TypedViewScope($doc->children);
        // Only a tree that no parse gave can hold an include that no source tells of.
        $this->includes = $includes && TypedSources::origin($doc)?->includeSources !== [];
    }

    public function of(Node $node): TypedViewScope
    {
        if (!$this->includes) {
            return $this->top;
        }
        $this->scopes ??= $this->walked();

        return $this->scopes[$node] ?? $this->top;
    }

    /**
     * A copy the render writes in place of a node stands in the file of that node.
     */
    public function standIn(Node $copy, Node $original): void
    {
        $scope = $this->of($original);
        if ($this->scopes !== null) {
            $this->scopes[$copy] = $scope;
        }
    }

    /**
     * A file without link definitions gives every key the definition of the file around it, so only the nodes of the
     * other files need an entry.
     *
     * @return \WeakMap<\MarkupCarve\Carve\Ast\Node, \MarkupCarve\Carve\Html\Typed\TypedViewScope>
     */
    private function walked(): WeakMap
    {
        /** @var \WeakMap<\MarkupCarve\Carve\Ast\Node, \MarkupCarve\Carve\Html\Typed\TypedViewScope> $scopes */
        $scopes = new WeakMap();
        $walker = new NodeWalker($this->doc);
        $pending = [[$this->doc, $this->top]];
        while ($pending !== []) {
            [$node, $scope] = array_pop($pending);
            if ($scope !== $this->top && ($node instanceof Link || $node instanceof Image || $node instanceof Directive)) {
                $scopes[$node] = $scope;
            }
            if ($node instanceof IncludeNode && $node->children !== null) {
                $scope = (new TypedViewScope($node->children, $scope))->referenceScope();
            }
            foreach ($walker->children($node) as $child) {
                if (!$child instanceof Text) {
                    $pending[] = [$child, $scope];
                }
            }
        }

        return $scopes;
    }
}
