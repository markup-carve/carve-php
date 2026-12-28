<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Enum\RefForm;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\CellParagraph;
use MarkupCarve\Carve\Ast\Node\HardBreak;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\Ruby;
use MarkupCarve\Carve\Ast\Node\TableCell;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Layout\Layout;
use MarkupCarve\Carve\Layout\LayoutNode;
use MarkupCarve\Carve\Layout\LayoutWrap;

/**
 * C2-W-067: no mark crosses a row of a pipe table (C2-B-223), so a mark around a hard break of a cell is written as one mark
 * on each side of the break.
 *
 * @internal
 */
final class CellMarks
{
    /**
     * The forms that can close before a break and open again behind it. A note or an extension would become two.
     *
     * @var list<\MarkupCarve\Carve\Ast\NodeType>
     */
    public const SPLIT = [
        NodeType::Emphasis,
        NodeType::Strong,
        NodeType::Underline,
        NodeType::Strike,
        NodeType::Highlight,
        NodeType::Superscript,
        NodeType::Subscript,
        NodeType::Insert,
        NodeType::Delete,
        NodeType::Span,
        NodeType::Link,
        NodeType::SmallCaps,
    ];

    /**
     * A pipe behind an odd run of backslashes.
     *
     * @var string
     */
    private const ESCAPED_PIPE = '/(?<!\\\\)(?:\\\\\\\\)*\\\\\|/';

    /**
     * The split marks, by their path in the supplied tree.
     *
     * @var array<string, \MarkupCarve\Carve\Ast\Node>
     */
    public array $split = [];

    /**
     * The path in the supplied tree of each node of a changed cell, by its path in the written tree.
     *
     * @var array<string, string>
     */
    private array $origins = [];

    /**
     * The path in the written tree of each node of a changed cell, by its path in the supplied one; null for a split mark.
     *
     * @var array<string, string|null>
     */
    private array $moved = [];

    public function __construct(private readonly NodeRead $read)
    {
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $cell
     * @param string $path
     *
     * @return \MarkupCarve\Carve\Ast\Node|null Null where the cell has no mark to split.
     */
    public function cell(Node $cell, string $path): ?Node
    {
        $block = $this->read->childList($cell)[0] ?? null;
        $children = $this->read->childList($block);
        if (!$cell instanceof TableCell || !$block instanceof CellParagraph || !$this->holdsMarkedBreak($children)) {
            return null;
        }
        $list = $path . '/children/0/children';
        $items = $this->items($children, $list);
        $this->place($items, $list);

        return $this->read->withChildren($cell, [$this->read->withChildren($block, $this->nodes($items))]);
    }

    /**
     * The layout record with each entry below a changed cell at its new path; the entry of a split mark goes.
     */
    public function layout(?Layout $layout): ?Layout
    {
        if ($layout === null || $this->moved === []) {
            return $layout;
        }

        return $layout->withNodes(array_values(array_filter(array_map($this->entry(...), $layout->nodes))));
    }

    /**
     * The path in the supplied tree of `$path` in the written one.
     */
    public function origin(string $path): string
    {
        return $this->mapped($this->origins, $path) ?? $path;
    }

    private function entry(LayoutNode $entry): ?LayoutNode
    {
        $path = $this->mapped($this->moved, $entry->path);
        if ($path === null) {
            return null;
        }
        $wraps = [];
        foreach ($entry->wraps ?? [] as $wrap) {
            $at = $this->mapped($this->moved, $wrap->path);
            // A wrap of a split mark names no node, so the row breaks behind its hard breaks only.
            if ($at === null) {
                return $entry->withPath($path)->withWraps(null);
            }
            $wraps[] = new LayoutWrap($wrap->line, $at, $wrap->offset, $wrap->row, $wrap->col);
        }

        return $entry->withPath($path)->withWraps($entry->wraps === null ? null : $wraps);
    }

    /**
     * @param array<string, string|null> $paths
     * @param string $path
     */
    private function mapped(array $paths, string $path): ?string
    {
        for ($at = $path; $paths !== [] && $at !== ''; $at = substr($at, 0, (int)strrpos($at, '/'))) {
            if (array_key_exists($at, $paths)) {
                return $paths[$at] === null ? null : $paths[$at] . substr($path, strlen($at));
            }
        }

        return $path;
    }

    /**
     * @param list<\MarkupCarve\Carve\Writer\CellMarkItem> $items
     * @param string $path The path of their list in the written tree.
     */
    private function place(array $items, string $path): void
    {
        foreach ($items as $at => $item) {
            $here = $path . '/' . $at;
            $this->origins[$here] = $item->path;
            if ($item->children === null) {
                $this->moved[$item->path] = $here;
                foreach ($item->bases as $base => $content) {
                    $this->place($content, $here . $base);
                }
            } else {
                $this->moved[$item->path] = null;
                $this->place($item->children, $here . '/children');
            }
        }
    }

    /**
     * @param list<\MarkupCarve\Carve\Writer\CellMarkItem> $items
     *
     * @return list<\MarkupCarve\Carve\Ast\Node>
     */
    private function nodes(array $items): array
    {
        return array_map(static fn (CellMarkItem $item): Node => $item->node, $items);
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     */
    private function holdsMarkedBreak(array $nodes): bool
    {
        foreach ($nodes as $node) {
            if ($node instanceof Ruby && $this->baseHoldsMarkedBreak($node)) {
                return true;
            }
            if (!$node instanceof Text && $this->isMark($node) && $this->holdsBreak($node)) {
                return true;
            }
        }

        return false;
    }

    /**
     * C2-A-175: a ruby base is written flat into the row, so a mark in it splits as one of the cell does.
     */
    private function baseHoldsMarkedBreak(Ruby $ruby): bool
    {
        foreach ($ruby->pairs as $pair) {
            if ($this->holdsMarkedBreak($this->read->nodes($pair, 'base') ?? [])) {
                return true;
            }
        }

        return false;
    }

    private function holdsBreak(Node $mark): bool
    {
        foreach ($this->read->childList($mark) as $child) {
            if ($child instanceof HardBreak || ($this->isMark($child) && $this->holdsBreak($child))) {
                return true;
            }
        }

        return false;
    }

    private function isMark(Node $node): bool
    {
        return in_array($this->read->kind($node), self::SPLIT, true);
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param string $path
     * @param bool $rubies
     *
     * @return list<\MarkupCarve\Carve\Writer\CellMarkItem>
     */
    private function items(array $nodes, string $path, bool $rubies = true): array
    {
        $items = [];
        foreach ($nodes as $at => $node) {
            $here = $path . '/' . $at;
            // A ruby inside a mark stays whole: the mark around it would cross the row.
            if ($rubies && $node instanceof Ruby && $this->baseHoldsMarkedBreak($node)) {
                $items[] = $this->ruby($node, $here);

                continue;
            }
            $content = $this->isMark($node) ? $this->items($this->read->childList($node), $here . '/children', false) : [];
            if (!$this->holdsBreakItem($content)) {
                $items[] = new CellMarkItem($node, $here);

                continue;
            }
            $this->split[$here] = $node;
            $this->moved[$here] = null;
            foreach ($this->parts($node, $here, $content) as $part) {
                $items[] = $part;
            }
        }

        return $items;
    }

    /**
     * The ruby with the marks of its bases split.
     */
    private function ruby(Ruby $ruby, string $path): CellMarkItem
    {
        $pairs = [];
        $bases = [];
        foreach ($ruby->pairs as $at => $pair) {
            $base = '/pairs/' . $at . '/base';
            $bases[$base] = $this->items($this->read->nodes($pair, 'base') ?? [], $path . $base);
            $pairs[] = $this->read->with($pair, ['base' => $this->nodes($bases[$base])]);
        }

        return new CellMarkItem($ruby->withPairs($pairs), $path, null, $bases);
    }

    /**
     * @param list<\MarkupCarve\Carve\Writer\CellMarkItem> $items
     */
    private function holdsBreakItem(array $items): bool
    {
        foreach ($items as $item) {
            if ($item->node instanceof HardBreak) {
                return true;
            }
        }

        return false;
    }

    /**
     * The mark on each side of its breaks, and the breaks between them.
     *
     * @param \MarkupCarve\Carve\Ast\Node $mark
     * @param string $path
     * @param list<\MarkupCarve\Carve\Writer\CellMarkItem> $content
     *
     * @return list<\MarkupCarve\Carve\Writer\CellMarkItem>
     */
    private function parts(Node $mark, string $path, array $content): array
    {
        $parts = [];
        $side = [];
        // The text of a part is not the label of a collapsed or shortcut reference. A key with an escaped pipe has no full
        // form in a cell, since the cell takes that backslash (C2-B-169), so such a link keeps its form and the loss report.
        $full = $mark instanceof Link && $mark->key !== null && !preg_match(self::ESCAPED_PIPE, $mark->key);
        $mark = $full ? $this->read->with($mark, ['refForm' => RefForm::Full]) : $mark;
        $next = $mark;
        foreach ([...$content, null] as $item) {
            if ($item !== null && !$item->node instanceof HardBreak) {
                $side[] = $item;

                continue;
            }
            if (!$this->isBlank($side)) {
                $parts[] = new CellMarkItem($this->read->withChildren($next, $this->nodes($side)), $path, $side);
                $next = $this->withoutId($mark);
            }
            if ($item !== null) {
                $parts[] = $item;
            }
            $side = [];
        }

        return $parts;
    }

    /**
     * Whether the nodes write nothing but spaces, which the edge of a fragment drops.
     *
     * @param list<\MarkupCarve\Carve\Writer\CellMarkItem> $items
     */
    private function isBlank(array $items): bool
    {
        foreach ($items as $item) {
            if (!$item->node instanceof Text || $item->node->attrs !== null || trim($item->node->value, " \t") !== '') {
                return false;
            }
        }

        return true;
    }

    /**
     * An id names one element, so only the first part of a mark keeps it.
     */
    private function withoutId(Node $mark): Node
    {
        $attrs = $mark->attrs ?? null;
        if (!$attrs instanceof Attributes || $attrs->id === null) {
            return $mark;
        }

        return $this->read->with($mark, [
            'attrs' => $attrs->classes === null && $attrs->keyValues === null ? null : $attrs->withId(null),
        ]);
    }
}
