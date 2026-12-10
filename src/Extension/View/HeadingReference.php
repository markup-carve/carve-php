<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension\View;

use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Generated\Link;
use MarkupCarve\Carve\Ast\Node;
use SplObjectStorage;
use function in_array;

/**
 * `Navigation::headingReference()`: a class on each reference link a heading resolves (C2-H-083).
 *
 * @internal
 */
final readonly class HeadingReference implements ScopedViewTransform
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
        return $this->transformIn($view, null, new ViewTypography());
    }

    public function transformIn(Document $view, ?IncludeScope $scope, ViewTypography $typography): Document
    {
        $links = new SplObjectStorage();
        foreach ((new HeadingTitles($this->owner, $scope, $typography))->headingReferences($view) as $link) {
            $links[$link] = true;
        }
        if ($links->count() === 0) {
            return $view;
        }

        return ViewRewrite::document($view, function (Node $node) use ($links): ?array {
            if (!$node instanceof Link || !$links->offsetExists($node)) {
                return null;
            }
            $own = $node->attrs->classes ?? [];
            $added = array_values(array_filter($this->classes, static fn (string $c): bool => !in_array($c, $own, true)));

            return [$node->withAttrs($this->edit->attributes($node->attrs?->id, [...$own, ...$added], $node->attrs->keyValues ?? []))];
        }, true);
    }
}
