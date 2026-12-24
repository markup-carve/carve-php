<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

use Closure;
use WeakMap;

/**
 * C2-H-186: the elements an import reads as a snippet use where they stand. Of two with one ordinal, that is the first in
 * the document.
 *
 * @internal
 */
final class SnippetUses
{
    /**
     * Block elements that hold inline content.
     *
     * @var array<string>
     */
    private const INLINE_SLOTS = ['p', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'dt', 'summary', 'legend'];

    /**
     * @var \WeakMap<\MarkupCarve\Carve\Import\HtmlNode, true>
     */
    private WeakMap $uses;

    /**
     * @param \MarkupCarve\Carve\Import\HtmlNode $root
     * @param \Closure(\MarkupCarve\Carve\Import\HtmlNode): bool $leaves Names the paragraphs that a later pass turns into
     *     something else.
     */
    public function __construct(HtmlNode $root, private readonly Closure $leaves)
    {
        $this->uses = new WeakMap();
        $ordinals = [];
        $pending = [[$root, false]];
        while ($pending !== []) {
            [$node, $inline] = array_pop($pending);
            $ordinal = $this->ordinal($node);
            if ($ordinal !== null && !isset($ordinals[$ordinal])) {
                $ordinals[$ordinal] = true;
                $this->uses[$node] = true;
            } elseif (!$this->readsNoElements($node, $inline)) {
                $inline = $inline || $this->holdsInline($node);
                foreach (array_reverse($node->content ?? $node->children) as $child) {
                    if ($child->isElement()) {
                        $pending[] = [$child, $inline];
                    }
                }
            }
        }
    }

    public function has(HtmlNode $node): bool
    {
        return isset($this->uses[$node]);
    }

    /**
     * The ordinal of a carrier whose mode is read on this element.
     */
    private function ordinal(HtmlNode $node): ?string
    {
        $value = $node->attr('data-carve-snippet');
        if ($value === null) {
            return null;
        }
        $carrier = new SnippetCarrier($value);
        $isRead = $node->name === 'p'
            ? $carrier->mode === 'block' && !($this->leaves)($node)
            : $carrier->mode === 'inline' && !Elements::isBlock($node);

        return $isRead ? $carrier->ordinal : null;
    }

    /**
     * Whether the content of an element is read as text, kept as raw HTML or dropped; in inline content a `<pre>` is a
     * span (C2-M-014).
     */
    private function readsNoElements(HtmlNode $node, bool $inline): bool
    {
        if (!$node->isElement()) {
            return false;
        }

        return ($node->name === 'pre' && !$inline) || $node->name === 'code' || $node->name === 'math'
            || in_array(Elements::treatment($node), ['raw', 'drop'], true);
    }

    private function holdsInline(HtmlNode $node): bool
    {
        return $node->isElement() && (!Elements::isBlock($node) || in_array($node->name, self::INLINE_SLOTS, true));
    }
}
