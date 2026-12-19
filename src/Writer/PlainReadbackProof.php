<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\AstVersion;
use MarkupCarve\Carve\Ast\BlockContent;
use MarkupCarve\Carve\Ast\Enum\BulletChar;
use MarkupCarve\Carve\Ast\Enum\ListSpacing;
use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\CellParagraph;
use MarkupCarve\Carve\Ast\Node\Code;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Emphasis;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\ListItem;
use MarkupCarve\Carve\Ast\Node\ListNode;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Strong;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\Node\TableBody;
use MarkupCarve\Carve\Ast\Node\TableCell;
use MarkupCarve\Carve\Ast\Node\TableHead;
use MarkupCarve\Carve\Ast\Node\TableRow;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Ast\Value\ListNodeMarkerBullet;
use MarkupCarve\Carve\Generated\WriterBlocks as Shape;
use MarkupCarve\Carve\Generated\WriterDelimiters as Marks;
use MarkupCarve\Carve\Generated\WriterInline as Atom;
use MarkupCarve\Carve\Generated\WriterPositions as Position;
use ReflectionClass;
use ReflectionProperty;

/**
 * A small closed grammar whose canonical spelling has one readback. The proof deliberately rejects any source whose
 * block or inline ownership depends on an escape, an attribute, a reference, a position, or a parser option. It is
 * independent of the local writer: it builds the safe spelling from the typed tree and compares the complete bytes.
 * A rejected tree uses the ordinary parse and repair path.
 *
 * @internal
 */
final class PlainReadbackProof
{
    /**
     * Fields the closed grammar does not spell. Each node class has one allowed field list here.
     *
     * @var array<class-string<\MarkupCarve\Carve\Ast\Node>, list<\ReflectionProperty>>
     */
    private array $properties = [];

    public function proves(Document $tree, string $source): bool
    {
        // The parser fills stages, but the writer never spells them or compares them on read-back.
        if ($tree->astVersion !== AstVersion::CURRENT || !$this->plain($tree, ['children', 'astVersion', 'stages'])) {
            return false;
        }
        $blocks = [];
        $previousList = false;
        foreach ($tree->children as $child) {
            if ($previousList && $child instanceof ListNode) {
                return false;
            }
            $block = $this->block($child);
            if ($block === null) {
                return false;
            }
            $blocks[] = $block;
            $previousList = $child instanceof ListNode;
        }

        return implode("\n\n", $blocks) . "\n" === $source;
    }

    private function block(BlockContent $node): ?string
    {
        if ($node instanceof Heading) {
            if (!$this->plain($node, ['children', 'level']) || $node->level < Shape::HEADING_MIN || $node->level > Shape::HEADING_MAX) {
                return null;
            }
            $text = $this->inlines($node->children);

            return $this->safeLead($text) ? str_repeat(Position::HEADING, $node->level) . ' ' . $text : null;
        }
        if ($node instanceof Paragraph) {
            if (!$this->plain($node, ['children'])) {
                return null;
            }
            $text = $this->inlines($node->children);

            return $this->safeLead($text) ? $text : null;
        }
        if ($node instanceof ListNode) {
            return $this->list($node);
        }

        return $node instanceof Table ? $this->table($node) : null;
    }

    private function list(ListNode $node): ?string
    {
        if (
            !$this->plain($node, ['children', 'marker', 'spacing']) || $node->spacing !== ListSpacing::Tight
            || !$node->marker instanceof ListNodeMarkerBullet
            || $node->marker->char !== BulletChar::Hyphen || $node->children === []
        ) {
            return null;
        }
        $lines = [];
        foreach ($node->children as $item) {
            if (
                !$item instanceof ListItem || !$this->plain($item, ['children']) || count($item->children) < 1
                || count($item->children) > 2
            ) {
                return null;
            }
            $paragraph = $item->children[0];
            $text = $paragraph instanceof Paragraph ? $this->block($paragraph) : null;
            if ($text === null) {
                return null;
            }
            $nested = $item->children[1] ?? null;
            if ($nested !== null) {
                if (!$nested instanceof ListNode) {
                    return null;
                }
                $nestedText = $this->list($nested);
                if ($nestedText === null) {
                    return null;
                }
                $text .= "\n  " . str_replace("\n", "\n  ", $nestedText);
            }
            $lines[] = '- ' . $text;
        }

        return implode("\n", $lines);
    }

    private function table(Table $node): ?string
    {
        if (
            !$this->plain($node, ['children', 'columns']) || count($node->children) !== 2
            || !$node->children[0] instanceof TableHead || !$node->children[1] instanceof TableBody
            || $node->children[0]->children === [] || $node->children[1]->children === []
            || $node->columns === []
        ) {
            return null;
        }
        foreach ($node->columns as $column) {
            if (!$this->plain($column, [])) {
                return null;
            }
        }
        $lines = [];
        foreach ($node->children as $section) {
            if (!$this->plain($section, ['children'])) {
                return null;
            }
            foreach ($section->children as $row) {
                $line = $this->row($row, $section instanceof TableHead, count($node->columns));
                if ($line === null) {
                    return null;
                }
                $lines[] = $line;
            }
        }

        return $lines === [] ? null : implode("\n", $lines);
    }

    private function row(Node $row, bool $header, int $columns): ?string
    {
        if (!$row instanceof TableRow || !$this->plain($row, ['children']) || count($row->children) !== $columns) {
            return null;
        }
        $cells = [];
        foreach ($row->children as $cell) {
            if (
                !$cell instanceof TableCell || $cell->header !== $header
                || !$this->plain($cell, ['children', 'header']) || count($cell->children) !== 1
            ) {
                return null;
            }
            $paragraph = $cell->children[0];
            if (!$paragraph instanceof CellParagraph || !$this->plain($paragraph, ['children'])) {
                return null;
            }
            $text = $this->inlines($paragraph->children);
            if (!$this->safeCell($text)) {
                return null;
            }
            $cells[] = Shape::PIPE . ($header ? Shape::HEADER : '') . ' ' . $text . ' ';
        }

        return implode('', $cells) . Shape::PIPE;
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Ast\InlineContent> $children
     */
    private function inlines(array $children): ?string
    {
        if ($children === []) {
            return null;
        }
        $parts = [];
        foreach ($children as $child) {
            $part = $this->inline($child);
            if ($part === null) {
                return null;
            }
            $parts[] = $part;
        }
        foreach ($children as $index => $child) {
            if ($child instanceof Text) {
                continue;
            }
            if ($index > 0 && !str_ends_with($parts[$index - 1], ' ')) {
                return null;
            }
            if (isset($parts[$index + 1]) && !str_starts_with($parts[$index + 1], ' ')) {
                return null;
            }
        }

        return implode('', $parts);
    }

    private function inline(InlineContent $node): ?string
    {
        if ($node instanceof Text) {
            return $this->plain($node, ['value']) && preg_match('/\A[A-Za-z0-9 ,]+\z/D', $node->value) === 1
                ? $node->value : null;
        }
        if ($node instanceof Code) {
            return $this->plain($node, ['value']) && preg_match('/\A[A-Za-z0-9]+\z/D', $node->value) === 1
                ? '`' . $node->value . '`' : null;
        }
        if ($node instanceof Strong || $node instanceof Emphasis) {
            if (!$this->plain($node, ['children'])) {
                return null;
            }
            foreach ($node->children as $child) {
                if ($child instanceof Strong || $child instanceof Emphasis) {
                    return null;
                }
            }
            $body = $this->inlines($node->children);
            $mark = Marks::BARE[$node instanceof Strong ? NodeType::Strong->value : NodeType::Emphasis->value];

            return $body === null || trim($body) !== $body ? null : $mark . $body . $mark;
        }
        if (
            $node instanceof Link && $this->plain($node, ['children', 'href']) && $node->href !== null
            && preg_match('~\Ahttps?://[A-Za-z0-9./_-]+\z~D', $node->href) === 1
            && !str_contains($node->href, '..')
        ) {
            $label = $this->inlines($node->children);

            return $label === null || trim($label) !== $label ? null : Atom::OPEN
                . $label . Atom::CLOSE . Atom::TAIL . $node->href . Atom::TAIL_END;
        }

        return null;
    }

    private function safeLead(?string $text): bool
    {
        return $text !== null && ctype_alpha($text[0]) && !str_ends_with($text, ' ');
    }

    private function safeCell(?string $text): bool
    {
        return $text !== null && !str_ends_with($text, ' ')
            && (ctype_alnum($text[0]) || preg_match('/\A(?:\*[A-Za-z0-9]+\*|`[A-Za-z0-9]+`)\z/D', $text) === 1);
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param list<string> $fields The only non-null fields this closed grammar reads.
     */
    private function plain(Node $node, array $fields): bool
    {
        $key = $node::class;
        $this->properties[$key] ??= array_values(array_filter(
            (new ReflectionClass($node))->getProperties(ReflectionProperty::IS_PUBLIC),
            static fn (ReflectionProperty $property): bool => !in_array($property->getName(), $fields, true),
        ));
        foreach ($this->properties[$key] as $property) {
            if (!$property->isInitialized($node) || $property->getValue($node) !== null) {
                return false;
            }
        }

        return true;
    }
}
