<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use Closure;
use MarkupCarve\Carve\Ast\AstVersion;
use MarkupCarve\Carve\Ast\Enum\RefForm;
use MarkupCarve\Carve\Ast\Enum\TableCellSpan;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\CellParagraph;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\RawInline;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\TableCell;
use MarkupCarve\Carve\Ast\Node\Text;
use ReflectionProperty;

/**
 * The writer's node edits and the nodes it makes, behind `NodeRead`: an edit is a copy of the readonly node with the
 * changed fields.
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 *
 * @internal
 */
trait NodeReadEdit
{
    /**
     * A copy of `$node` with `$fields` set; a field already present keeps its place.
     *
     * @template T of \MarkupCarve\Carve\Ast\Node
     *
     * @param T $node
     * @param array<string, mixed> $fields
     *
     * @return T
     */
    public function with(Node $node, array $fields): Node
    {
        return new ($node::class)(...array_merge((array)$node, $fields));
    }

    /**
     * A copy of `$node` with `$children`.
     *
     * @template T of \MarkupCarve\Carve\Ast\Node
     *
     * @param T $node
     * @param array<\MarkupCarve\Carve\Ast\Node> $children
     *
     * @return T
     */
    public function withChildren(Node $node, array $children): Node
    {
        return $this->with($node, ['children' => $children]);
    }

    /**
     * A copy of a text-like `$node` with `$value`.
     *
     * @template T of \MarkupCarve\Carve\Ast\Node
     *
     * @param T $node
     * @param string $value
     *
     * @return T
     */
    public function withValue(Node $node, string $value): Node
    {
        return $this->with($node, ['value' => $value]);
    }

    /**
     * A copy of `$node` without the optional `$fields`.
     *
     * @template T of \MarkupCarve\Carve\Ast\Node
     *
     * @param T $node
     * @param string ...$fields
     *
     * @return T
     */
    public function without(Node $node, string ...$fields): Node
    {
        return $this->with($node, array_fill_keys($fields, null));
    }

    /**
     * `$node` with none of `$fields`, or with an empty text in one that it cannot do without.
     *
     * @template T of \MarkupCarve\Carve\Ast\Node
     *
     * @param T $node
     * @param array<string, true> $fields
     *
     * @return T
     */
    public function emptied(Node $node, array $fields): Node
    {
        $changes = [];
        foreach (array_keys($fields) as $field) {
            if ($this->has($node, $field)) {
                $isOptional = (new ReflectionProperty($node, $field))->getType()?->allowsNull() === true;
                $changes[$field] = $isOptional ? null : (is_string($node->{$field}) ? '' : $node->{$field});
            }
        }

        return $changes === [] ? $node : $this->with($node, $changes);
    }

    /**
     * A copy of `$node` with `$each` applied to every node its fields hold, in a field, a list or a map at any depth;
     * null where `$each` changes none. `$each` returns null for a node it leaves as it is. Value objects are not walked.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param \Closure(\MarkupCarve\Carve\Ast\Node): (\MarkupCarve\Carve\Ast\Node|null) $each
     * @param array<string> $skip The fields left as they are.
     */
    public function withEachNode(Node $node, Closure $each, array $skip = []): ?Node
    {
        $changes = [];
        foreach ($this->fieldValues($node) as $name => $value) {
            if (!in_array($name, $skip, true)) {
                $changed = $this->eachNode($value, $each);
                if ($changed !== null) {
                    $changes[(string)$name] = $changed;
                }
            }
        }
        $copy = $changes === [] ? $node : $this->with($node, $changes);
        $slots = !in_array('slots', $skip, true) ? $this->slots($node) : [];
        $changedSlots = $slots === [] ? null : $this->eachNode($slots, $each);
        if (is_array($changedSlots)) {
            return $this->withSlots($copy, $this->slotLists($changedSlots));
        }

        return $changes === [] ? null : $copy;
    }

    /**
     * A copy of `$node` with the key-value pairs of its attributes set to `$pairs`.
     *
     * @template T of \MarkupCarve\Carve\Ast\Node
     *
     * @param T $node
     * @param array<int, array{string, string}> $pairs
     *
     * @return T
     */
    public function withKeyValues(Node $node, array $pairs): Node
    {
        $attrs = $this->attributes($node);

        return $attrs === null ? $node : $this->with($node, ['attrs' => $attrs->withKeyValues($pairs)]);
    }

    public function text(string $value): Text
    {
        return new Text($value);
    }

    public function softBreak(): SoftBreak
    {
        return new SoftBreak();
    }

    public function rawInline(string $format, string $value): RawInline
    {
        return new RawInline($format, $value);
    }

    /**
     * A paragraph, or the paragraph of a table cell.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $children
     * @param bool $inCell
     */
    public function paragraph(array $children, bool $inCell = false): Paragraph|CellParagraph
    {
        /** @var array<int, \MarkupCarve\Carve\Ast\InlineContent> $children */
        return $inCell ? new CellParagraph($children) : new Paragraph($children);
    }

    /**
     * A document of `$blocks`.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $blocks
     */
    public function document(array $blocks): Document
    {
        /** @var array<int, \MarkupCarve\Carve\Ast\BlockContent> $blocks */
        return new Document($blocks, AstVersion::CURRENT);
    }

    /**
     * A full reference link without children.
     */
    public function fullReference(?string $key, string $href): Link
    {
        return new Link(
            [],
            href: $href,
            key: $key,
            namespace: $key === null ? null : 'link',
            refForm: $key === null ? null : RefForm::Full,
        );
    }

    /**
     * The empty cell of a span mark, `<` or `^` (C2-B-172).
     */
    public function spanMark(string $span): TableCell
    {
        return new TableCell([], false, TableCellSpan::from($span));
    }

    public function emptyCell(): TableCell
    {
        return new TableCell([new CellParagraph([])], false);
    }

    /**
     * `$each` applied to a node, or to the nodes in a list or a map at any depth.
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<mixed> $value
     * @param \Closure(\MarkupCarve\Carve\Ast\Node): (\MarkupCarve\Carve\Ast\Node|null) $each
     *
     * @return \MarkupCarve\Carve\Ast\Node|array<mixed>|null
     */
    private function eachNode(Node|array $value, Closure $each): Node|array|null
    {
        if ($value instanceof Node) {
            return $each($value);
        }
        $any = false;
        foreach ($value as $key => $item) {
            $changed = is_array($item) || $item instanceof Node ? $this->eachNode($item, $each) : null;
            if ($changed !== null) {
                $value[$key] = $changed;
                $any = true;
            }
        }

        return $any ? $value : null;
    }

    /**
     * @param array<mixed> $slots
     *
     * @return array<string, array<int, \MarkupCarve\Carve\Ast\Node>>
     */
    private function slotLists(array $slots): array
    {
        $out = [];
        foreach ($slots as $name => $blocks) {
            $out[(string)$name] = [];
            foreach (is_array($blocks) ? $blocks : [] as $block) {
                if ($block instanceof Node) {
                    $out[(string)$name][] = $block;
                }
            }
        }

        return $out;
    }
}
