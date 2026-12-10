<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use Closure;
use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Json\TreeReader;
use MarkupCarve\Carve\Json\TypedNodeMap;
use MarkupCarve\Carve\Json\TypedTree;
use MarkupCarve\Carve\Json\ViewCheck;
use MarkupCarve\Carve\Node;
use UnexpectedValueException;

/**
 * A document transform written against engine nodes: it edits an engine copy of the readonly view, and its result is
 * read back into readonly nodes.
 *
 * @internal Goes with the engine nodes (#6658).
 */
final readonly class EngineViewTransform implements ViewTransform
{
    /**
     * @param \Closure(\MarkupCarve\Carve\Node): \MarkupCarve\Carve\Node $engine
     */
    public function __construct(public Closure $engine)
    {
    }

    public function transform(Document $view): Document
    {
        return $this->checked($view, []);
    }

    /**
     * The engine result takes the engine's tree check, which sees values the readonly nodes cannot hold (an integer
     * beyond 2^53). A result equal to the view leaves the view; a top-level block equal to one of the view's keeps the
     * view's node, so a copy or a carrier of the view stays the node the render knows.
     *
     * @param \MarkupCarve\Carve\Ast\Generated\Document $view
     * @param array{}|array{extensions: array<int|string, \MarkupCarve\Carve\Extension\ExtensionDefinition|string>} $readerOptions
     *   The options of `TreeReader::check()`.
     *
     * @throws \UnexpectedValueException
     */
    public function checked(Document $view, array $readerOptions): Document
    {
        $internal = TypedTree::toInternal($view);
        $before = Extensions::copy($internal);
        $changed = ($this->engine)($internal);
        if (Extensions::same($changed, $before)) {
            return $view;
        }
        $changed->syncKinds();
        if (!ViewCheck::passes($changed, $readerOptions)) {
            TreeReader::checkTreeOf($changed, $readerOptions);
        }
        $result = (new TypedNodeMap())->typed($changed);
        if (!$result instanceof Document) {
            throw new UnexpectedValueException('document transform did not return a document');
        }

        return $result->withChildren($this->kept($changed->children ?? [], $before->children ?? [], $view->children, $result->children));
    }

    /**
     * @param array<\MarkupCarve\Carve\Node> $changed
     * @param array<\MarkupCarve\Carve\Node> $before
     * @param array<\MarkupCarve\Carve\Ast\BlockContent> $viewChildren
     * @param array<int, \MarkupCarve\Carve\Ast\BlockContent> $read
     *
     * @return array<int, \MarkupCarve\Carve\Ast\BlockContent>
     */
    private function kept(array $changed, array $before, array $viewChildren, array $read): array
    {
        if (count($before) !== count($viewChildren)) {
            return $read;
        }
        foreach ($changed as $i => $child) {
            $at = $this->equalAt($child, $i, $before);
            if ($at !== null) {
                $read[$i] = $viewChildren[$at];
            }
        }

        return $read;
    }

    /**
     * @param \MarkupCarve\Carve\Node $child
     * @param int $i
     * @param array<\MarkupCarve\Carve\Node> $before
     */
    private function equalAt(Node $child, int $i, array $before): ?int
    {
        if (isset($before[$i]) && Extensions::same($child, $before[$i])) {
            return $i;
        }
        foreach ($before as $at => $node) {
            if ($at !== $i && Extensions::same($child, $node)) {
                return $at;
            }
        }

        return null;
    }
}
