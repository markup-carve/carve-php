<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use Closure;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Json\TreeReader;
use MarkupCarve\Carve\Json\TypedNodeMap;
use MarkupCarve\Carve\Json\TypedTree;
use MarkupCarve\Carve\Json\ViewCheck;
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
     * @param \MarkupCarve\Carve\Ast\Node\Document $view
     * @param array{}|array{extensions: array<int|string, \MarkupCarve\Carve\Extension\ExtensionDefinition|string>} $readerOptions
     *   The options of `TreeReader::check()`.
     * @param string|null $source The main source, which the offsets of a node the transform builds are read against.
     * @param (\Closure(\MarkupCarve\Carve\Ast\Node\SnippetDefinition): void)|null $authored Told each definition
     *   of the result that is one of the view's (C2-N-095).
     *
     * @throws \UnexpectedValueException
     */
    public function checked(Document $view, array $readerOptions, ?string $source = null, ?Closure $authored = null): Document
    {
        $internal = TypedTree::toInternal($view);
        $marks = new AuthoredMarks();
        $marks->mark($view, $internal);
        $originals = array_values($internal->children ?? []);
        $before = Extensions::copy($internal);
        $changed = ($this->engine)($internal);
        if (Extensions::same($changed, $before)) {
            return $view;
        }
        $changed->syncKinds();
        if (!ViewCheck::passes($changed, $readerOptions)) {
            TreeReader::checkTreeOf($changed, $readerOptions + [TreeReader::RENDER_VIEW => true]);
        }
        $map = new TypedNodeMap($source === null ? [] : ['' => $source]);
        $result = $map->typed($changed);
        if (!$result instanceof Document) {
            throw new UnexpectedValueException('document transform did not return a document');
        }
        $result = $marks->restore($result, $map);
        if ($authored !== null) {
            array_map($authored, $marks->kept);
        }
        $kept = new KeptBlocks($originals, array_values($before->children ?? []), $view->children);

        return $result->withChildren($kept->in(array_values($changed->children ?? []), $result->children));
    }
}
