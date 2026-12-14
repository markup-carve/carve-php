<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use Djot\Node\Inline\EscapedText;
use Djot\Node\Inline\Image;
use Djot\Node\Inline\Link;
use Djot\Node\Inline\Text;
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
        return $this->collapsedKeys[$node] ?? $this->escapedCollapsedKey($node, $key);
    }

    /**
     * The Djot library drops escapes from a collapsed label's key. Carve keeps them in the key.
     */
    private function escapedCollapsedKey(Link $node, string $key): string
    {
        $source = '';
        $escaped = false;
        foreach ($node->getChildren() as $child) {
            if (!$child instanceof Text && !$child instanceof EscapedText) {
                return $key;
            }
            if ($child instanceof EscapedText) {
                $source .= '\\';
                $escaped = true;
            }
            $source .= $child->getContent();
        }

        return $escaped && preg_replace('/\\\\(.)/u', '$1', $source) === $key ? $source : $key;
    }

    /**
     * @param \Djot\Node\Inline\Image $image
     * @param array<\Djot\Node\Node> $children
     */
    public function holdImageChildren(Image $image, array $children): void
    {
        $this->imageChildren[$image] = $children;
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
