<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use MarkupCarve\Carve\Ast\Generated\Text;
use MarkupCarve\Carve\Ast\Node as ReadonlyNode;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Ast\Value\Position;
use MarkupCarve\Carve\Json\TreeEncoder;
use MarkupCarve\Carve\Json\TreeEquality;
use MarkupCarve\Carve\Writer\Kinds;
use MarkupCarve\Carve\Writer\ReadbackPrint;

/**
 * A node of a tree the comparison reads: the comparison keys what it asks for by node identity, as carve-js does by
 * object (write-check.ts), not by path. A read-back is a view of its readonly node; a written node still holds the
 * array node the writer walks (until the writer input is readonly), and `path` is its place in that array tree.
 *
 * @internal
 */
final class Node
{
    /**
     * The written array node, kept for repeated group writes.
     *
     * @var array<string, mixed>|null
     */
    private ?array $written = null;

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
        $this->written = $fields;
        $this->value = is_string($fields['value'] ?? null) ? $fields['value'] : null;
        $pos = TreeEncoder::offsets($fields['pos'] ?? null);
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
        $mirror = new self(Kinds::name($node), $path, $node);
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
        // Generated nodes hold public properties only, so the cast keys them by name, without access checks.
        foreach ((array)$node as $name => $field) {
            if ($field instanceof ReadonlyNode) {
                $slots[$name] = [self::view($field, $this->prints, $name === 'caption' ? "{$this->path}/caption" : '')];
            } elseif (is_array($field) && self::isReadonlyList($field)) {
                $list = array_map(fn (ReadonlyNode $child): self => self::view($child, $this->prints), $field);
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
     * @phpstan-assert-if-true list<\MarkupCarve\Carve\Ast\Node> $field
     *
     * @param array<mixed> $field
     */
    private static function isReadonlyList(array $field): bool
    {
        if ($field === [] || !array_is_list($field)) {
            return false;
        }
        foreach ($field as $item) {
            if (!$item instanceof ReadonlyNode) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether a field of a readonly node holds a slot: a node, or a list of nodes.
     */
    private static function isSlot(mixed $field): bool
    {
        return $field instanceof ReadonlyNode || (is_array($field) && self::isReadonlyList($field));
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
     * C2-A-175: the inline content in written order; a ruby gives each base, then its annotation (carve-js
     * `writtenInlines`).
     *
     * @return list<\MarkupCarve\Carve\Writer\Check\Node>
     */
    public function writtenInlines(): array
    {
        if ($this->kind !== NodeType::Ruby) {
            return $this->children();
        }
        $nodes = [];
        foreach ($this->slot('pairs') ?? [] as $pair) {
            array_push($nodes, ...($pair->slot('base') ?? []), ...($pair->slot('annotation') ?? []));
        }

        return $nodes;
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

        return $this->written !== null && array_key_exists('children', $this->written);
    }

    public function field(string $name): mixed
    {
        if ($this->written !== null) {
            return $this->written[$name] ?? null;
        }
        if ($this->read === null) {
            return $name === 'type' ? $this->kind : null;
        }

        return match ($name) {
            'type' => $this->kind,
            'value' => $this->value,
            'pos' => $this->start !== null && $this->end !== null ? $this->start << 32 | $this->end : null,
            default => $this->readField($name),
        };
    }

    /**
     * A field of a read-back other than its type, value and offsets, in the array form `fieldMap()` gives it.
     */
    private function readField(string $name): mixed
    {
        $field = $this->read !== null && property_exists($this->read, $name) ? $this->read->{$name} : null;
        if ($field === null || self::isSlot($field)) {
            return null;
        }
        $value = is_string($field) || is_int($field) || is_bool($field) ? $field : $this->prints?->fieldValue($field);

        return $value === [] && isset(TreeEncoder::OMIT_EMPTY[$name]) ? null : $value;
    }

    public function string(string $name): ?string
    {
        $value = $this->field($name);

        return is_string($value) ? $value : null;
    }

    /**
     * Scalar fields for a comparison that enumerates them: the fields that are not node lists, in the array form the
     * written nodes have; a read-back gives its type, value and offsets last.
     *
     * @return array<string, mixed>
     */
    public function fieldMap(): array
    {
        if ($this->written !== null) {
            $fields = $this->written;
            foreach ($this->slotLists() as $name => $_) {
                unset($fields[$name]);
            }

            return $fields;
        }
        if ($this->read === null) {
            return ['type' => $this->kind];
        }

        return $this->readFields($this->read);
    }

    /**
     * @return array<string, mixed>
     */
    private function readFields(ReadonlyNode $node): array
    {
        $fields = [];
        $children = null;
        foreach ((array)$node as $name => $field) {
            if ($field === null || $name === 'value' || $name === 'pos' || self::isSlot($field)) {
                continue;
            }
            $value = is_string($field) || is_int($field) || is_bool($field) ? $field : $this->prints?->fieldValue($field);
            if ($name === 'children') {
                $children = $value;
            } elseif ($value !== [] || !isset(TreeEncoder::OMIT_EMPTY[$name])) {
                $fields[$name] = $value;
            }
        }
        if ($children !== null) {
            $fields['children'] = $children;
        }
        $fields['type'] = $this->kind;
        if ($this->value !== null) {
            $fields['value'] = $this->value;
        }
        if ($this->start !== null && $this->end !== null) {
            $fields['pos'] = $this->start << 32 | $this->end;
        }

        return $fields;
    }

    /**
     * `TreeEquality::fingerprint()` of the node's array form; two nodes are equal where their prints are.
     */
    public function print(): string
    {
        return $this->print ??= $this->read !== null && $this->prints !== null
            ? $this->prints->printNode($this->read)
            : TreeEquality::fingerprint($this->toArray());
    }

    public function isBreak(): bool
    {
        return $this->kind === NodeType::SoftBreak || $this->kind === NodeType::HardBreak;
    }

    /**
     * The array node of a written node, or the array form of a read-back (positions included).
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        if ($this->written !== null) {
            return $this->written;
        }
        $node = $this->fieldMap();
        foreach ($this->slotLists() as $name => $list) {
            $node[$name] = $name === 'caption' && count($list) === 1 && $list[0]->path === "{$this->path}/caption"
                ? $list[0]->toArray()
                : array_map(static fn (self $child): array => $child->toArray(), $list);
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
