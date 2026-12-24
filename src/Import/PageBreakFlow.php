<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

/**
 * C2-M-124: the children of a flow as the page pass writes them. The break behind one element and the break in front of
 * the next stand at the same place, so one is written.
 *
 * @internal
 */
final class PageBreakFlow
{
    /**
     * @var array<int, \MarkupCarve\Carve\Import\HtmlNode>
     */
    private array $nodes = [];

    /**
     * Whether the last content is the break behind an element: one the pass wrote, or an `<hr>` that became it.
     */
    private bool $endsInBreak = false;

    /**
     * The index of that break when the pass wrote it.
     */
    private ?int $written = null;

    public function add(HtmlNode $node): void
    {
        $this->nodes[] = $node;
        if (!$node->isBlank() && !$node->isComment()) {
            $this->endsInBreak = false;
            $this->written = null;
        }
    }

    public function before(): void
    {
        if ($this->endsInBreak) {
            $this->endsInBreak = false;
            $this->written = null;

            return;
        }
        $this->add(self::rule());
    }

    public function after(): void
    {
        $this->add(self::rule());
        $this->endsInBreak = true;
        $this->written = array_key_last($this->nodes);
    }

    /**
     * An `<hr>` that is the break of the sides it declares.
     */
    public function mark(HtmlNode $node, PageBreakStyle $style): void
    {
        if ($style->before && $this->written !== null) {
            unset($this->nodes[$this->written]);
        }
        $classes = $node->classes();
        if (!in_array('page-break', $classes, true)) {
            $node->attrs['class'] = implode(' ', [...$classes, 'page-break']);
        }
        $this->add($node);
        $this->endsInBreak = $style->after;
    }

    public function writeTo(HtmlNode $parent): void
    {
        $parent->children = array_values($this->nodes);
        foreach ($parent->children as $child) {
            $child->parent = $parent;
        }
    }

    private static function rule(): HtmlNode
    {
        return new HtmlNode(HtmlNode::ELEMENT, 'hr', ['class' => 'page-break']);
    }
}
