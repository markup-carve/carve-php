<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

use SplObjectStorage;

/**
 * C2-H-186: the snippet carriers a walk in document order finds that the reader takes as uses. The walk runs ahead of
 * the reader, so it keeps ordinals of its own.
 *
 * @internal
 */
final class SnippetWalk
{
    /**
     * @var array<string>
     */
    private const INLINE_CONTENT = [
        'p', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'dt', 'caption', 'figcaption',
        'summary', 'legend',
    ];

    /**
     * @var array<string>
     */
    private const TABLE_STRUCTURE = ['table', 'thead', 'tbody', 'tfoot', 'tr'];

    /**
     * @var array<string, true>
     */
    public array $ordinals = [];

    /**
     * @var \SplObjectStorage<\MarkupCarve\Carve\Import\HtmlNode, true>
     */
    private SplObjectStorage $uses;

    /**
     * Whether each cell holds a block, asked once per cell.
     *
     * @var \SplObjectStorage<\MarkupCarve\Carve\Import\HtmlNode, bool>
     */
    private SplObjectStorage $cells;

    public function __construct()
    {
        $this->uses = new SplObjectStorage();
        $this->cells = new SplObjectStorage();
    }

    public function isUse(HtmlNode $node): bool
    {
        return isset($this->uses[$node]);
    }

    /**
     * Whether the reader takes the element as an inline use: the first well-formed inline carrier of its ordinal.
     */
    public function claims(HtmlNode $node, bool $inline): bool
    {
        $value = $node->attr('data-carve-snippet');
        if ($value === null) {
            return false;
        }
        $carrier = new SnippetCarrier($value);
        $read = $inline ? $carrier->mode === 'inline' : $carrier->mode === 'block' && $node->isElement('p');
        if (!$read || isset($this->ordinals[$carrier->ordinal])) {
            return false;
        }
        $this->ordinals[$carrier->ordinal] = true;
        if ($inline) {
            $this->uses[$node] = true;
        }

        return $inline;
    }

    /**
     * Whether `$child` is offered to the inline reader; a block element in inline content is too.
     */
    public function readsInline(HtmlNode $parent, bool $inline, HtmlNode $child): bool
    {
        if ($inline || in_array($parent->name, self::INLINE_CONTENT, true)) {
            return true;
        }
        if (in_array($parent->name, self::TABLE_STRUCTURE, true)) {
            return false;
        }
        if (($parent->isElement('td') || $parent->isElement('th')) && !$this->holdsBlock($parent)) {
            return true;
        }

        return !self::isBlockElement($child);
    }

    private function holdsBlock(HtmlNode $cell): bool
    {
        if (!isset($this->cells[$cell])) {
            $this->cells[$cell] = array_filter($cell->children, self::isBlockElement(...)) !== [];
        }

        return $this->cells[$cell];
    }

    private static function isBlockElement(HtmlNode $node): bool
    {
        return $node->isElement() && Elements::isBlock($node);
    }
}
