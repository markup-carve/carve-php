<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use Djot\Node\Inline\Image;
use Djot\Node\Inline\Link;
use WeakMap;

/**
 * Source keys and flattened image children retained for Djot reference diagnostics.
 *
 * @internal
 */
trait DjotDiagnosticReferences
{
    /**
     * The authored labels of collapsed links, folded as Carve keys them.
     *
     * @var \WeakMap<\Djot\Node\Inline\Link, string>
     */
    private WeakMap $collapsedKeys;

    /**
     * Parsed children of the temporary link that supplied each image alt.
     *
     * @var \WeakMap<\Djot\Node\Inline\Image, array<\Djot\Node\Node>>
     */
    private WeakMap $imageChildren;

    private function initDiagnosticReferences(): void
    {
        $this->collapsedKeys = new WeakMap();
        $this->imageChildren = new WeakMap();
    }

    public function setCollapsedKey(Link $node, string $key): void
    {
        $this->collapsedKeys[$node] = $key;
    }

    private function collapsedKey(Link $node, string $key): string
    {
        return $this->collapsedKeys[$node] ?? $key;
    }

    /**
     * Whether the reference names a heading outside the notes whose id Carve gives.
     */
    public function namesGeneratedHeading(Link|Image $node): bool
    {
        $key = $this->referenceKey($node);

        return $key !== null && ($this->generatedHeadings[$key] ?? false) && !isset($this->authoredReferenceKeys[$key]);
    }

    /**
     * The authored `][label]{attributes}` of a reference.
     */
    public function referenceSource(Link|Image $node): string
    {
        return $this->djotInline->referenceSources[$node] ?? DjotShadowedReferences::suffix($node);
    }

    /**
     * The authored suffix of a reference with an empty key and without attributes, which stays text.
     */
    public function emptyReferenceSource(Link|Image $node): ?string
    {
        return $this->referenceKey($node) === '' && $node->getAttributes() === [] && ($node instanceof Image || !$this->holdsLink($node))
            ? $this->referenceSource($node) : null;
    }

    private function holdsLink(Link $link): bool
    {
        $pending = $link->getChildren();
        while ($pending !== []) {
            $child = array_pop($pending);
            if ($child instanceof Link || $child instanceof Image) {
                return true;
            }
            array_push($pending, ...$child->getChildren());
        }

        return false;
    }

    /**
     * @param \Djot\Node\Inline\Image $image
     * @param array<\Djot\Node\Node> $children
     */
    public function holdImageChildren(Image $image, array $children): void
    {
        $this->imageChildren[$image] = $children;
    }

    /**
     * The content of an image, whose node holds only its alt text.
     *
     * @return array<\Djot\Node\Node>
     */
    public function imageChildren(Image $image): array
    {
        return $this->imageChildren[$image] ?? [];
    }

    public function unresolvedImageLinks(Image $image): int
    {
        $pending = $this->imageChildren[$image] ?? [];
        $count = 0;
        while ($pending !== []) {
            $child = array_pop($pending);
            if ($child instanceof Link && $this->hasUndefinedReference($child)) {
                $count++;
            }
            foreach ($child->getChildren() as $nested) {
                $pending[] = $nested;
            }
            if ($child instanceof Image) {
                foreach ($this->imageChildren[$child] ?? [] as $nested) {
                    $pending[] = $nested;
                }
            }
        }

        return $count;
    }
}
