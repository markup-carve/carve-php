<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\Directive;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Image;
use MarkupCarve\Carve\Ast\Node\IncludeNode;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\SmartPunctuation;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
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
    use TypedChildren;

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
            foreach ($this->below($node, $walker) as $child) {
                $isText = $child instanceof Text || $child instanceof SoftBreak || $child instanceof SmartPunctuation;
                if ($isText || !$child instanceof Node) {
                    continue;
                }
                if ($scope !== $this->top && $this->looksUp($child)) {
                    $scopes[$child] = $scope;
                }
                $inside = $scope;
                if ($child instanceof IncludeNode && $child->children !== null) {
                    $inside = (new TypedViewScope($child->children, $scope))->referenceScope();
                }
                $pending[] = [$child, $inside];
            }
        }

        return $scopes;
    }

    private function looksUp(Node $node): bool
    {
        return (($node instanceof Link || $node instanceof Image) && $node->key !== null) || $node instanceof Directive;
    }

    /**
     * The nodes below `$node`. The walker, which reads every slot of any kind, costs several times as much, so it reads
     * only the kinds that the renderer has no direct list for.
     *
     * @return array<object>
     */
    private function below(Node $node, NodeWalker $walker): array
    {
        if ($node instanceof BlockExtension || $node instanceof InlineExtension) {
            return $walker->children($node);
        }
        try {
            return $this->childrenOf($node)[1];
        } catch (UnsupportedNode) {
            return $walker->children($node);
        }
    }
}
