<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension\View;

use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Generated\Link;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Extension\ViewTransform;
use SplObjectStorage;

/**
 * `Navigation::headingReference()`: a class on each reference link a heading resolves (C2-H-083).
 *
 * @internal
 */
final readonly class HeadingReference implements ViewTransform
{
    private ViewEdit $edit;

    /**
     * @param string $owner
     * @param list<string> $classes
     */
    public function __construct(private string $owner, private array $classes)
    {
        $this->edit = new ViewEdit();
    }

    public function transform(Document $view): Document
    {
        $links = new SplObjectStorage();
        foreach ((new HeadingTitles($this->owner))->headingReferences($view) as $link) {
            $links[$link] = true;
        }
        if ($links->count() === 0) {
            return $view;
        }

        return ViewRewrite::document($view, function (Node $node) use ($links): ?array {
            if (!$node instanceof Link || !$links->contains($node)) {
                return null;
            }
            $own = $node->attrs->classes ?? [];
            $added = array_values(array_filter($this->classes, static fn (string $c): bool => !in_array($c, $own, true)));

            return [$node->withAttrs($this->edit->attributes($node->attrs?->id, [...$own, ...$added], $node->attrs->keyValues ?? []))];
        }, true);
    }
}
