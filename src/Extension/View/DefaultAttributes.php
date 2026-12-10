<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension\View;

use MarkupCarve\Carve\Ast\Attributed;
use MarkupCarve\Carve\Ast\ChildListRewriter;
use MarkupCarve\Carve\Ast\ChildSlot;
use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Extension\ViewTransform;
use function in_array;

/**
 * `Transforms::defaultAttributes()`: default attributes per node type, merged under the authored ones.
 *
 * @internal
 */
final readonly class DefaultAttributes implements ViewTransform
{
    private ViewEdit $edit;

    /**
     * @param array<string, array<string, string>> $defaults Node type to its default attributes.
     */
    public function __construct(private array $defaults)
    {
        $this->edit = new ViewEdit();
    }

    public function transform(Document $view): Document
    {
        return (new ChildListRewriter($this->edited(...), [ChildSlot::Fallback]))->document($view);
    }

    /**
     * @param list<\MarkupCarve\Carve\Ast\Node> $nodes
     *
     * @return list<\MarkupCarve\Carve\Ast\Node>
     */
    private function edited(array $nodes): array
    {
        return array_map($this->applied(...), $nodes);
    }

    private function applied(Node $node): Node
    {
        $defaults = $this->defaults[$node->type()->value] ?? null;
        if ($defaults === null || !$node instanceof Attributed) {
            return $node;
        }
        $authored = $node->attributes();
        $id = $authored?->id;
        $classes = $authored->classes ?? [];
        $pairs = $authored->keyValues ?? [];
        foreach ($defaults as $name => $value) {
            if ($name === 'class') {
                foreach (explode(' ', $value) as $class) {
                    if ($class !== '' && !in_array($class, $classes, true)) {
                        $classes[] = $class;
                    }
                }
            } elseif ($name === 'id') {
                $id ??= $value;
            } elseif (!in_array($name, array_column($pairs, 0), true)) {
                $pairs[] = [$name, $value];
            }
        }
        $attrs = $this->edit->attributes($id, $classes, $pairs);

        return $attrs === null ? $node : $node->withAttrs($attrs);
    }
}
