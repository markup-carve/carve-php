<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Generated\IncludeNode;
use MarkupCarve\Carve\Ast\Generated\SnippetDefinition;
use MarkupCarve\Carve\Ast\Node as TypedNode;
use MarkupCarve\Carve\Extension\View\ViewRewrite;
use MarkupCarve\Carve\Json\TypedNodeMap;
use MarkupCarve\Carve\Node;

/**
 * C2-N-095 through an engine-node transform: the definitions of the view are marked on the engine copy, as
 * `Expander::markDefinitions()` marks the view the engine hands a transform. A definition the transform keeps, edits in
 * place or clones keeps the mark; in the readonly result it takes the position of the view's definition, by which the
 * render knows a `with...()` copy of an authored definition. A definition the transform builds has no mark.
 *
 * @internal Goes with EngineViewTransform.
 */
final class AuthoredMarks
{
    /**
     * @var string
     */
    private const MARK = 'carveViewDefinition';

    /**
     * The view's definitions among the blocks of the document and of its expanded includes.
     *
     * @var array<int, \MarkupCarve\Carve\Ast\Generated\SnippetDefinition>
     */
    private array $definitions = [];

    /**
     * Marks the engine node of each definition of `$view`, which `$internal` was read from.
     */
    public function mark(Document $view, Node $internal): void
    {
        $map = new TypedNodeMap();
        $map->adopt($view, $internal);
        $lists = [$view->children];
        ViewRewrite::visit($view, static function (TypedNode $node) use (&$lists): void {
            if ($node instanceof IncludeNode && $node->children !== null) {
                $lists[] = $node->children;
            }
        }, true);
        foreach ($lists as $list) {
            foreach ($list as $node) {
                $engine = $node instanceof SnippetDefinition && $node->pos !== null ? $map->mapped($node) : null;
                if ($engine !== null) {
                    $engine->layout[self::MARK] = count($this->definitions);
                    $this->definitions[] = $node;
                }
            }
        }
    }

    /**
     * The readonly result with each marked definition at its view definition's position.
     */
    public function restore(Document $result, TypedNodeMap $map): Document
    {
        if ($this->definitions === []) {
            return $result;
        }

        return ViewRewrite::document($result, function (TypedNode $node) use ($map): SnippetDefinition|false|null {
            if (!$node instanceof SnippetDefinition) {
                return null;
            }
            $at = $map->mapped($node)->layout[self::MARK] ?? null;
            $pos = is_int($at) ? $this->definitions[$at]->pos ?? null : null;

            return $pos === null ? false : $node->withPos($pos);
        }, true, false);
    }
}
