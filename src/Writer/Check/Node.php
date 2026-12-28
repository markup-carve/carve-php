<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use LogicException;
use MarkupCarve\Carve\Ast\BlockContent;
use MarkupCarve\Carve\Ast\Node as ReadonlyNode;
use MarkupCarve\Carve\Ast\Node\Admonition;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\BlockQuote;
use MarkupCarve\Carve\Ast\Node\Caption;
use MarkupCarve\Carve\Ast\Node\DefinitionDescription;
use MarkupCarve\Carve\Ast\Node\Directive;
use MarkupCarve\Carve\Ast\Node\Div;
use MarkupCarve\Carve\Ast\Node\FigureGroup;
use MarkupCarve\Carve\Ast\Node\Footnote;
use MarkupCarve\Carve\Ast\Node\ListItem;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Section;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Ast\Value\Position;
use MarkupCarve\Carve\Json\TreeEncoder;
use MarkupCarve\Carve\Json\TreeEquality;
use MarkupCarve\Carve\Writer\Kinds;
use MarkupCarve\Carve\Writer\NodeRead;
use MarkupCarve\Carve\Writer\ReadbackPrint;
use MarkupCarve\Carve\Writer\ReadonlyInput;

/**
 * A node of a tree the comparison reads: the comparison keys what it asks for by node identity, as carve-js does by
 * object (write-check.ts), not by path. A read-back is a view of its readonly node; a written node still holds the
 * array node the writer walks (until the writer input is readonly), and `path` is its place in that array tree.
 *
 * @internal
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 */
final class Node
{
    /**
     * The fields the array form of a read-back holds after the others, in their order; all but `children` come from the
     * view's own properties.
     *
     * @var array<int, string>
     */
    private const ARRAY_LAST = ['children', 'type', 'value', 'pos'];

    /**
     * The written array node, kept for repeated group writes.
     *
     * @var array<string, mixed>|null
     */
    private ?array $writtenTree = null;

    /**
     * The readonly node a read-back view shows.
     */
    private ?ReadonlyNode $read = null;

    /**
     * The fingerprints of read-back nodes and the array form of their fields, which the comparison sets beside the
     * written array nodes.
     */
    private ?ReadbackPrint $prints = null;

    private ?string $print = null;

    /**
     * The read layer the views share; it holds no state of a comparison.
     */
    private static ?NodeRead $reader = null;

    /**
     * A sole child is held directly; other node lists keep their named slots.
     *
     * @var \MarkupCarve\Carve\Writer\Check\Node|array<string, list<\MarkupCarve\Carve\Writer\Check\Node>>|null
     */
    private array|self|null $slots = [];

    /**
     * The text of a text-like node, or null.
     */
    public ?string $value = null;

    /**
     * Start byte offset in the parsed source, or null.
     */
    public ?int $start = null;

    /**
     * End byte offset in the parsed source, or null.
     */
    public ?int $end = null;

    /**
     * The line (1-based) and column (1-based, in code points) a read-back node starts on, or null.
     */
    public ?int $line = null;

    public ?int $column = null;

    /**
     * Whether a paragraph without a path stands for the blocks of this container (`withoutBlocks()`).
     */
    public bool $emptied = false;

    /**
     * The kind of `type`; null for a type the AST does not name.
     */
    public readonly ?NodeType $kind;

    /**
     * @param string $type The node `type`.
     * @param string $path
     * @param array<string, mixed>|null $fields The fields of a written node that holds no node lists.
     */
    public function __construct(public readonly string $type, public readonly string $path, ?array $fields = null)
    {
        $this->kind = NodeType::tryFrom($type);
        if ($fields === null) {
            return;
        }
        if (is_string($fields['type'] ?? null) && $this->kind !== null) {
            $fields['type'] = $this->kind;
        }
        $this->hold($fields);
    }

    /**
     * Holds the written array node `$node`: its value and offsets are read once.
     *
     * @param array<mixed> $node
     */
    private function hold(array $node): void
    {
        $this->writtenTree = $node;
        $this->value = is_string($node['value'] ?? null) ? $node['value'] : null;
        $pos = TreeEncoder::offsets($node['pos'] ?? null);
        if ($pos !== null) {
            [$this->start, $this->end] = $pos;
        }
    }

    /**
     * The view of the written array node `$node` at `$path` and of every node below it.
     *
     * @param array<mixed> $node
     * @param string $path
     */
    public static function mirror(array $node, string $path = ''): self
    {
        if (is_string($node['type'] ?? null)) {
            $node = (new Kinds())->decoded($node);
        }
        $slots = [];
        foreach ($node as $name => $field) {
            $name = (string)$name;
            if (
                is_array($field) && !array_is_list($field) && $name !== 'attrs'
                && (($field['type'] ?? null) instanceof NodeType || is_string($field['type'] ?? null))
            ) {
                // A single node, as a caption: a slot of one, at the path of the field.
                $slots[$name] = [self::mirror($field, "{$path}/{$name}")];

                continue;
            }
            if (is_array($field) && self::isNodeList($field)) {
                $list = [];
                foreach ($field as $at => $child) {
                    if (is_array($child)) {
                        $list[] = self::mirror($child, "{$path}/{$name}/{$at}");
                    }
                }
                $slots[$name] = $list;
            }
        }
        $mirror = new self(Kinds::name($node), $path);
        $mirror->hold($node);
        $mirror->slots = self::packedSlots($slots);

        return $mirror;
    }

    /**
     * The view of the read-back node `$node` and of every node below it. Only a caption has a path, below `$path`.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param \MarkupCarve\Carve\Writer\ReadbackPrint|null $prints Fingerprints, and the array form of fields that are not
     *   strings, ints or bools; a node without such fields needs none.
     * @param string $path
     */
    public static function view(ReadonlyNode $node, ?ReadbackPrint $prints, string $path = ''): self
    {
        $view = new self($node->type()->value, $path);
        $view->read = $node;
        $view->prints = $prints;
        $view->slots = null;
        $value = property_exists($node, 'value') ? $node->value : null;
        $view->value = is_string($value) ? $value : null;
        $pos = property_exists($node, 'pos') ? $node->pos : null;
        if ($pos instanceof Position) {
            [$view->start, $view->end] = [$pos->startOffset, $pos->endOffset];
            [$view->line, $view->column] = [$pos->startLine, $pos->startColumn];
        }

        return $view;
    }

    /**
     * The view of a written readonly node at `$path`; `$prints` was made for written nodes.
     */
    public static function mirrorReadonly(ReadonlyNode $node, ReadbackPrint $prints, string $path = ''): self
    {
        $mirror = self::view($node, $prints, $path);
        // A written node's position record is a field, not a read-back offset.
        $mirror->start = null;
        $mirror->end = null;
        $mirror->line = null;
        $mirror->column = null;

        return $mirror;
    }

    /**
     * Makes the views of every node below this one now, so that they share heap pages.
     */
    public function expand(): void
    {
        $pending = [$this];
        while (($node = array_pop($pending)) !== null) {
            foreach ($node->slotLists() as $list) {
                array_push($pending, ...$list);
            }
        }
    }

    /**
     * The slots of a read-back view, made on first use: a long read-back is mostly compared by fingerprint, and the
     * views below the nodes a comparison walks are never needed.
     *
     * @return \MarkupCarve\Carve\Writer\Check\Node|array<string, list<\MarkupCarve\Carve\Writer\Check\Node>>
     */
    private function readSlots(ReadonlyNode $node): self|array
    {
        $slots = [];
        $children = null;
        foreach ((self::$reader ??= new NodeRead())->walkedValues($node) as $name => $field) {
            if ($field instanceof ReadonlyNode) {
                $slots[$name] = [
                    $this->prints !== null && $this->prints->written
                    ? self::mirrorReadonly($field, $this->prints, "{$this->path}/{$name}")
                    : self::view($field, $this->prints, $name === 'caption' ? "{$this->path}/caption" : ''),
                ];
            } elseif (is_array($field) && $field !== [] && array_is_list($field) && $field[0] instanceof ReadonlyNode) {
                // The generated nodes hold lists of one element type.
                $list = [];
                $written = $this->prints !== null && $this->prints->written ? $this->prints : null;
                foreach ($field as $at => $child) {
                    if ($child instanceof ReadonlyNode) {
                        $list[] = $written !== null
                            ? self::mirrorReadonly($child, $written, "{$this->path}/{$name}/{$at}")
                            : self::view($child, $this->prints);
                    }
                }
                if ($name === 'children') {
                    $children = $list;
                } else {
                    $slots[$name] = $list;
                }
            }
        }
        // The array form of a node holds its children after its other fields.
        if ($children !== null) {
            $slots['children'] = $children;
        }

        return self::packedSlots($slots);
    }

    /**
     * A text node made by the comparison, as a probe's stand-in; it has no path into a tree.
     */
    public static function text(string $value): self
    {
        return self::view(new Text($value), null);
    }

    /**
     * A node `type` made by the comparison around the nodes `children`.
     *
     * @param \MarkupCarve\Carve\Ast\NodeType $type
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $children
     */
    public static function of(NodeType $type, array $children): self
    {
        $node = new self($type->value, '');
        $node->slots = self::packedSlots(['children' => $children]);

        return $node;
    }

    /**
     * A copy with the children `$children`; its fields stay those of this node.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $children
     */
    public function withChildren(array $children): self
    {
        $node = clone $this;
        $node->slots = self::packedSlots(['children' => $children] + $this->slotLists());
        $node->print = null;

        return $node;
    }

    /**
     * The view of the made-up written container `$node` around the views `$children`. It has no path, so its nodes keep
     * the paths and identities the writer state knows them by.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $children
     */
    public static function around(ReadonlyNode $node, array $children): self
    {
        $view = self::view($node, null);
        foreach ($children as $child) {
            $view->prints ??= $child->prints;
        }
        $view->slots = self::packedSlots(['children' => $children]);

        return $view;
    }

    /**
     * A plain paragraph, which can neither fail nor change what stands beside it.
     */
    public function filler(): self
    {
        $text = new Text('x');

        return self::around(new Paragraph([$text]), [self::view($text, null)]);
    }

    /**
     * This written container with a plain paragraph in place of its blocks, or this table without rows. Its title and
     * caption stay.
     *
     * @throws \LogicException
     */
    public function withoutBlocks(): self
    {
        $filler = $this->filler();
        $paragraph = $filler->block();
        $node = $this->read;
        $children = $node instanceof Table ? [] : [$filler];
        $slots = ['children' => $children] + $this->slotLists();
        $view = self::view(match (true) {
            $node instanceof Table => $node->withChildren([]),
            $node instanceof BlockQuote, $node instanceof ListItem, $node instanceof DefinitionDescription,
            $node instanceof Footnote, $node instanceof Div, $node instanceof Admonition, $node instanceof Directive,
            $node instanceof FigureGroup, $node instanceof Section, $node instanceof BlockExtension,
            $node instanceof Caption => $node->withChildren([$paragraph]),
            default => throw new LogicException('A container has no readonly node: ' . $this->path),
        }, $this->prints, $this->path);
        $view->slots = self::packedSlots($slots);
        $view->emptied = true;

        return $view;
    }

    /**
     * `source()` of a block.
     *
     * @throws \LogicException
     */
    public function block(): BlockContent
    {
        return $this->read instanceof BlockContent ? $this->read : throw new LogicException('Not a block: ' . $this->path);
    }

    /**
     * The readonly node of a view.
     *
     * @throws \LogicException
     */
    public function source(): ReadonlyNode
    {
        return $this->read ?? throw new LogicException('A block has no readonly node: ' . $this->path);
    }

    /**
     * @param array<mixed> $field
     */
    private static function isNodeList(array $field): bool
    {
        if ($field === [] || !array_is_list($field)) {
            return false;
        }
        foreach ($field as $item) {
            if (!is_array($item) || !(($item['type'] ?? null) instanceof NodeType || is_string($item['type'] ?? null))) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, list<\MarkupCarve\Carve\Writer\Check\Node>> $slots
     *
     * @return \MarkupCarve\Carve\Writer\Check\Node|array<string, list<\MarkupCarve\Carve\Writer\Check\Node>>
     */
    private static function packedSlots(array $slots): self|array
    {
        return count($slots) === 1 && isset($slots['children'][0]) && count($slots['children']) === 1
            ? $slots['children'][0]
            : $slots;
    }

    /**
     * The readonly node of a read-back view, null for a written node.
     */
    public function readonly(): ?ReadonlyNode
    {
        return $this->read;
    }

    /**
     * @return array<string, list<\MarkupCarve\Carve\Writer\Check\Node>>
     */
    public function slotLists(): array
    {
        $slots = $this->slots();

        return $slots instanceof self ? ['children' => [$slots]] : $slots;
    }

    /**
     * @return list<\MarkupCarve\Carve\Writer\Check\Node>|null
     */
    public function slot(string $name): ?array
    {
        $slots = $this->slots();

        return $slots instanceof self ? ($name === 'children' ? [$slots] : null) : ($slots[$name] ?? null);
    }

    public function hasSlot(string $name): bool
    {
        $slots = $this->slots();

        return $slots instanceof self ? $name === 'children' : isset($slots[$name]);
    }

    /**
     * @return \MarkupCarve\Carve\Writer\Check\Node|array<string, list<\MarkupCarve\Carve\Writer\Check\Node>>
     */
    private function slots(): self|array
    {
        return $this->slots ??= $this->read !== null ? $this->readSlots($this->read) : [];
    }

    /**
     * carve-js `childNodes`.
     *
     * @return list<\MarkupCarve\Carve\Writer\Check\Node>
     */
    public function children(): array
    {
        return $this->slot('children') ?? [];
    }

    /**
     * The children the comparison reads: the cells of a row with the marks C2-W-145 adds (carve-js `addSpanMarks`), the
     * children otherwise.
     *
     * @return list<\MarkupCarve\Carve\Writer\Check\Node>
     */
    public function compared(): array
    {
        $marks = $this->prints?->marks;
        $cells = $marks?->rows[$this->path] ?? null;
        if ($marks === null || $cells === null) {
            return $this->children();
        }
        $marked = $marks->views($this->path);
        if ($marked === null) {
            $own = [];
            foreach ($this->children() as $child) {
                $own[$child->path] = $child;
            }
            $marked = [];
            foreach ($cells as [$cell, $path]) {
                $child = $own[$path] ?? null;
                $marked[] = $child !== null && $child->read === $cell
                    ? $child
                    : self::mirrorReadonly($cell, $this->prints, $path);
            }
            $marks->keep($this->path, $marked);
        }

        return $marked;
    }

    /**
     * C2-A-175: the inline content in written order; a ruby gives each base, then its annotation (carve-js
     * `writtenInlines`).
     *
     * @return list<\MarkupCarve\Carve\Writer\Check\Node>
     */
    public function writtenInlines(): array
    {
        return array_merge(...$this->writtenLists());
    }

    /**
     * C2-A-175: the lists of `writtenInlines()`. Those of a ruby stand apart, since the parentheses around an annotation
     * are written and no run of marks crosses them.
     *
     * @return list<list<\MarkupCarve\Carve\Writer\Check\Node>>
     */
    public function writtenLists(): array
    {
        if ($this->kind !== NodeType::Ruby) {
            return [$this->children()];
        }
        $lists = [];
        foreach ($this->slot('pairs') ?? [] as $pair) {
            array_push($lists, $pair->slot('base') ?? [], $pair->slot('annotation') ?? []);
        }

        return $lists;
    }

    /**
     * Whether the node has a `children` field (carve-js `'children' in node`).
     */
    public function hasChildren(): bool
    {
        if ($this->read !== null) {
            return property_exists($this->read, 'children') && is_array($this->read->children);
        }
        if ($this->hasSlot('children')) {
            return true;
        }

        return $this->writtenTree !== null && array_key_exists('children', $this->writtenTree);
    }

    public function field(string $name): mixed
    {
        if ($this->writtenTree !== null) {
            return $this->writtenTree[$name] ?? null;
        }
        if ($this->read !== null && $this->prints !== null && $this->prints->written) {
            return $this->readonlyField($this->read, $this->prints->arrays(), $name);
        }
        if ($name !== self::ARRAY_LAST[0] && in_array($name, self::ARRAY_LAST, true)) {
            return $this->ownField($name);
        }
        $field = $this->read !== null ? (self::$reader ??= new NodeRead())->field($this->read, $name) : null;
        if (
            $field === null || $field instanceof ReadonlyNode
            || (is_array($field) && $field !== [] && array_is_list($field) && $field[0] instanceof ReadonlyNode)
        ) {
            return null;
        }
        $value = is_string($field) || is_int($field) || is_bool($field) ? $field : $this->prints?->arrays()->value($field);

        return $value === [] && isset(TreeEncoder::OMIT_EMPTY[$name]) ? null : $value;
    }

    /**
     * `NodeRead::suppliedKinds()`; `field()` leaves the source record out.
     *
     * @return list<string>|null
     */
    public function suppliedKinds(): ?array
    {
        return (self::$reader ??= new NodeRead())->suppliedKinds($this->read);
    }

    /**
     * `NodeRead::isCoreSource()`; `field()` leaves the source record out.
     */
    public function isCoreSource(): bool
    {
        return (self::$reader ??= new NodeRead())->isCoreSource($this->read);
    }

    private function readonlyField(ReadonlyNode $node, ReadonlyInput $arrays, string $name): mixed
    {
        if ($name === 'type') {
            return $this->kind;
        }
        if ($name === 'value') {
            return $this->value;
        }
        if ($name === 'id' || ($name === 'pos' && !$arrays->positions())) {
            return null;
        }
        $field = (self::$reader ??= new NodeRead())->field($node, $name);
        if (is_string($field) || is_int($field) || is_bool($field)) {
            return $field;
        }

        return $arrays->fields($node)[$name] ?? null;
    }

    /**
     * The type, value or offsets of a node that is not written, as its array form holds them.
     */
    private function ownField(string $name): NodeType|string|int|null
    {
        return match ($name) {
            'type' => $this->kind,
            'value' => $this->read !== null ? $this->value : null,
            default => $this->read !== null && $this->start !== null && $this->end !== null ? $this->start << 32 | $this->end : null,
        };
    }

    public function string(string $name): ?string
    {
        $value = $this->field($name);

        return is_string($value) ? $value : null;
    }

    /**
     * The bare name this node is written as, or an empty string.
     */
    public function writtenName(): string
    {
        $name = match ($this->kind) {
            NodeType::Mention => 'target',
            NodeType::Tag => 'name',
            NodeType::Abbreviation => 'key',
            default => null,
        };

        $hosts = $this->field('attrs') ?? $this->field('lang') ?? $this->field('dir');

        return $name === null || $hosts !== null ? '' : $this->string($name) ?? '';
    }

    /**
     * Scalar fields for a comparison that enumerates them: the fields that are not node lists, in the array form the
     * written nodes have; a read-back gives its type, value and offsets last.
     *
     * @return array<string, mixed>
     */
    public function fieldMap(): array
    {
        if ($this->writtenTree !== null) {
            $fields = $this->writtenTree;
            foreach ($this->slotLists() as $name => $_) {
                unset($fields[$name]);
            }

            return $fields;
        }
        if ($this->read === null) {
            return ['type' => $this->kind];
        }
        if ($this->prints !== null && $this->prints->written) {
            $fields = $this->prints->arrays()->fields($this->read);
            foreach ($this->slotLists() as $name => $_) {
                unset($fields[$name]);
            }

            return $fields;
        }

        // A read-back gives its fields in the order of its array form, then its type, value and offsets.
        $fields = [];
        foreach ((self::$reader ??= new NodeRead())->fields($this->read) as $name => $_) {
            $name = (string)$name;
            $value = in_array($name, self::ARRAY_LAST, true) ? null : $this->field($name);
            if ($value !== null) {
                $fields[$name] = $value;
            }
        }
        foreach (self::ARRAY_LAST as $name) {
            $value = $this->field($name);
            if ($value !== null) {
                $fields[$name] = $value;
            }
        }

        return $fields;
    }

    /**
     * `TreeEquality::fingerprint()` of the node's array form; two nodes are equal where their prints are.
     */
    public function print(): string
    {
        return $this->print ??= $this->read !== null && $this->prints !== null && !$this->prints->marks?->holds($this->path)
            ? $this->prints->printNode($this->read)
            : TreeEquality::fingerprint($this->toArray());
    }

    /**
     * How many lines below its own start the content of a parsed paragraph begins, as behind attribute lines, and the
     * byte it begins at; null where it begins on the first line.
     *
     * @return array{int, int}|null
     */
    public function contentBelow(): ?array
    {
        $first = $this->children()[0] ?? null;
        if ($this->line === null || $first?->line === null || $first->start === null || $first->line === $this->line) {
            return null;
        }

        return [$first->line - $this->line, $first->start];
    }

    public function isBreak(): bool
    {
        return $this->kind === NodeType::SoftBreak || $this->kind === NodeType::HardBreak;
    }

    /**
     * Whether the source holds a blank line, which ends the block there. A code span has none (C2-W-016).
     */
    public function holdsBlankLine(): bool
    {
        if (
            $this->value !== null && $this->kind !== NodeType::Text && $this->kind !== NodeType::Code
            && preg_match(PlacedLines::BLANK_LINE, $this->value) === 1
        ) {
            return true;
        }
        foreach (Compare::isInlineParent($this) ? $this->children() : [] as $child) {
            if ($child->holdsBlankLine()) {
                return true;
            }
        }

        return false;
    }

    /**
     * The array node of a written node, or the array form of a read-back (positions included).
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        if ($this->writtenTree !== null) {
            return $this->writtenTree;
        }
        $node = $this->fieldMap();
        $position = null;
        if ($this->prints !== null && $this->prints->written) {
            $position = $node['pos'] ?? null;
            unset($node['pos']);
        }
        $lists = $this->slotLists();
        // An empty node list has no slot, but the array form holds it, with the marks of a row a span fills (C2-W-145).
        if ($this->read !== null && !isset($lists['children']) && !array_key_exists('children', $node) && $this->hasChildren()) {
            $lists['children'] = [];
        }
        foreach ($lists as $name => $list) {
            $list = $name === 'children' ? $this->compared() : $list;
            $node[$name] = $name === 'caption' && count($list) === 1 && $list[0]->path === "{$this->path}/caption"
                ? $list[0]->toArray()
                : array_map(static fn (self $child): array => $child->toArray(), $list);
        }
        if ($position !== null) {
            $node['pos'] = $position;
        }

        return $node;
    }

    /**
     * The node at `$path` below this node, by its mirror path.
     */
    public function find(string $path): ?self
    {
        if ($path === $this->path) {
            return $this;
        }
        foreach ($this->slotLists() as $list) {
            foreach ($list as $child) {
                if ($path === $child->path || str_starts_with($path, $child->path . '/')) {
                    return $child->find($path);
                }
            }
        }

        return null;
    }
}
