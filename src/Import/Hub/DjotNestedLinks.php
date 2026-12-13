<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use Closure;
use Djot\Node\Inline\Link;
use MarkupCarve\Carve\Import\HtmlNode;

/**
 * carve#7237 (carve-js `import/src/djot-nested-links.ts`): the HTML parser splits nested anchors. A temporary span
 * keeps the Djot link tree intact until the HTML importer has parsed it; restoring the anchor there preserves both
 * destinations and reference carriers.
 *
 * @internal
 */
final class DjotNestedLinks
{
    private ?string $marker = null;

    /**
     * @var array<bool> Per link being rendered, whether a link inside it is unresolved.
     */
    private array $pending = [];

    private bool $carried = false;

    /**
     * @param string $input
     * @param \Closure(\Djot\Node\Inline\Link): bool $unresolved
     * @param \Closure(\Djot\Node\Inline\Link): ?string $reference The reference key of a reference link.
     * @param \Closure(string): bool $headingReference Whether a key names a heading's implicit reference.
     */
    public function __construct(
        private readonly string $input,
        private readonly Closure $unresolved,
        private readonly Closure $reference,
        private readonly Closure $headingReference,
    ) {
    }

    /**
     * @param \Djot\Node\Inline\Link $node
     * @param \Closure(): string $original
     */
    public function render(Link $node, Closure $original): string
    {
        $nested = $this->pending !== [];
        $this->pending[] = false;
        try {
            $html = $original();
            $hasUnresolvedChild = $this->pending[array_key_last($this->pending)];
            $key = ($this->reference)($node);
            if ($hasUnresolvedChild && $key !== null && !($this->headingReference)($key) && str_starts_with($html, '<a ')) {
                // C2-I-072 keys a collapsed Carve reference by its written text, which includes unresolved inner
                // brackets. Djot keys it by plain text. A full reference keeps the resolved outer destination. A
                // heading's reference keeps its destination, which takes the native heading id (carve#7221).
                $escaped = str_replace(['&', '"', '<'], ['&amp;', '&quot;', '&lt;'], $key);
                $html = '<a data-carve-ref="' . $escaped . '"' . substr($html, 2);
            }
            if (!$nested || !str_starts_with($html, '<a ') || !str_ends_with($html, '</a>')) {
                return $html;
            }
            $this->carried = true;
            $this->marker ??= $this->markerFor();

            return '<span ' . $this->marker . substr($html, 2, -4) . '</span>';
        } finally {
            $within = array_pop($this->pending);
            if ($this->pending !== [] && ($within || ($this->unresolved)($node))) {
                $this->pending[array_key_last($this->pending)] = true;
            }
        }
    }

    public function restore(HtmlNode $root): void
    {
        if (!$this->carried || $this->marker === null) {
            return;
        }
        $pending = [$root];
        while ($pending !== []) {
            $node = array_pop($pending);
            foreach ($node->children as $child) {
                if ($child->isElement()) {
                    $pending[] = $child;
                }
            }
            if (!$node->isElement('span') || !array_key_exists($this->marker, $node->attrs)) {
                continue;
            }
            unset($node->attrs[$this->marker]);
            $node->name = 'a';
        }
    }

    /**
     * A marker absent from authored input, so it cannot change an authored span.
     */
    private function markerFor(): string
    {
        $base = 'data-carve-djot-nested-link';
        $lower = strtolower($this->input);
        if (!str_contains($lower, $base)) {
            return $base;
        }
        for ($index = 0;; $index++) {
            $name = $base . '-' . $index;
            if (!str_contains($lower, $name)) {
                return $name;
            }
        }
    }
}
