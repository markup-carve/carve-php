<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension\View;

use MarkupCarve\Carve\Ast\Attributed;
use MarkupCarve\Carve\Ast\ChildListRewriter;
use MarkupCarve\Carve\Ast\ChildSlot;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Extension\DefaultAttributes;
use MarkupCarve\Carve\Extension\ViewTransform;
use function in_array;

/**
 * `Transforms::defaultAttributes()`: default attributes per node type, merged under the authored ones.
 *
 * @internal
 */
final readonly class DefaultAttributesTransform implements ViewTransform
{
    private ViewEdit $edit;

    /**
     * @param list<\MarkupCarve\Carve\Extension\DefaultAttributes> $defaults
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
        if (!$node instanceof Attributed) {
            return $node;
        }
        $defaults = array_filter($this->defaults, static fn (DefaultAttributes $default): bool => $default->type === $node->type());
        if ($defaults === []) {
            return $node;
        }
        $authored = $node->attributes();
        $id = $authored?->id;
        $classes = $authored->classes ?? [];
        $pairs = $authored->keyValues ?? [];
        foreach ($defaults as $default) {
            $id ??= $default->attrs->id;
            foreach ($default->attrs->classes ?? [] as $class) {
                if (!in_array($class, $classes, true)) {
                    $classes[] = $class;
                }
            }
            foreach ($default->attrs->keyValues ?? [] as [$name, $value]) {
                if (!in_array($name, array_column($pairs, 0), true)) {
                    $pairs[] = [$name, $value];
                }
            }
        }
        $attrs = $this->edit->attributes($id, $classes, $pairs);

        return $attrs === null ? $node : $node->withAttrs($attrs);
    }
}
