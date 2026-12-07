<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Json\TreeEncoder;
use MarkupCarve\Carve\Writer\Kinds;

/**
 * A node of a tree the comparison reads, as an object: the comparison keys what it asks for by node identity, as
 * carve-js does by object (write-check.ts), not by path. `path` is the node's place in the array tree it mirrors.
 *
 * @internal
 */
final class Node
{
    /**
     * The source tree node of a write, kept for repeated group writes.
     *
     * @var array<string, mixed>|null
     */
    private ?array $writtenTree = null;

    private bool $readback = false;

    /**
     * A sole child is held directly; other node lists keep their named slots.
     *
     * @var \MarkupCarve\Carve\Writer\Check\Node|array<string, list<\MarkupCarve\Carve\Writer\Check\Node>>
     */
    private array|self $slots = [];

    /**
     * The text of a text-like node, or null.
     */
    public ?string $value;

    /**
     * Start byte offset in the parsed source, or null.
     */
    public ?int $start = null;

    /**
     * End byte offset in the parsed source, or null.
     */
    public ?int $end = null;

    /**
     * The line (1-based) and column (1-based, in code points) the node starts on in a parse, or null.
     */
    public ?int $line = null;

    public ?int $column = null;

    /**
     * The kind of `type`; null for a type the AST does not name.
     */
    public readonly ?NodeType $kind;

    /**
     * @param string $type The `type` of the array node.
     * @param string $path
     * @param array<string, mixed> $fields The fields that are not node lists, `pos` included.
     */
    public function __construct(public string $type, public string $path, public array $fields)
    {
        $this->kind = NodeType::tryFrom($type);
        if (is_string($fields['type'] ?? null) && $this->kind !== null) {
            $this->fields['type'] = $this->kind;
        }
        $this->value = is_string($fields['value'] ?? null) ? $fields['value'] : null;
        $pos = TreeEncoder::offsets($fields['pos'] ?? null);
        if ($pos !== null) {
            [$this->start, $this->end] = $pos;
        }
    }

    /**
     * The mirror of the array node `$node` at `$path` and of every node below it.
     *
     * @param array<mixed> $node
     * @param string $path
     * @param bool $reuseWrittenTree
     * @param bool $readback The parsed comparison tree needs offsets and identity, but not source paths.
     */
    public static function mirror(array $node, string $path = '', bool $reuseWrittenTree = false, bool $readback = false): self
    {
        if (is_string($node['type'] ?? null)) {
            $node = (new Kinds())->decoded($node);
        }
        $fields = [];
        $slots = [];
        foreach ($node as $name => $field) {
            $name = (string)$name;
            if (
                is_array($field) && !array_is_list($field) && $name !== 'attrs'
                && (($field['type'] ?? null) instanceof NodeType || is_string($field['type'] ?? null))
            ) {
                // A single node, as a caption: a slot of one, at the path of the field.
                $childPath = $readback ? ($name === 'caption' ? "{$path}/caption" : '') : "{$path}/{$name}";
                $slots[$name] = [self::mirror($field, $childPath, $reuseWrittenTree, $readback)];

                continue;
            }
            if (is_array($field) && self::isNodeList($field)) {
                $list = [];
                foreach ($field as $at => $child) {
                    if (is_array($child)) {
                        $list[] = self::mirror($child, $readback ? '' : "{$path}/{$name}/{$at}", $reuseWrittenTree, $readback);
                    }
                }
                $slots[$name] = $list;

                continue;
            }
            $fields[$name] = $field;
        }
        $mirror = new self(Kinds::name($node), $path, $fields);
        $mirror->slots = self::packedSlots($slots);
        if ($reuseWrittenTree) {
            $mirror->writtenTree = $node;
            $mirror->fields = [];
        } elseif ($readback) {
            $mirror->readback = true;
            unset($mirror->fields['type'], $mirror->fields['value'], $mirror->fields['pos']);
        }

        return $mirror;
    }

    /**
     * Build a scoped read-back mirror while releasing its decoded array tree.
     *
     * @param array<mixed> $node
     * @param string $path
     */
    public static function mirrorConsumed(array &$node, string $path = ''): self
    {
        $type = Kinds::name($node);
        $fields = [];
        $slots = [];
        foreach (array_keys($node) as $name) {
            $field = &$node[$name];
            if (
                is_array($field) && !array_is_list($field) && $name !== 'attrs'
                && (($field['type'] ?? null) instanceof NodeType || is_string($field['type'] ?? null))
            ) {
                $childPath = $name === 'caption' ? "{$path}/caption" : '';
                $slots[(string)$name] = [self::mirrorConsumed($field, $childPath)];
            } elseif (is_array($field) && self::isNodeList($field)) {
                $list = [];
                foreach (array_keys($field) as $at) {
                    if (is_array($field[$at])) {
                        $list[] = self::mirrorConsumed($field[$at]);
                    }
                    unset($field[$at]);
                }
                $slots[(string)$name] = $list;
            } else {
                $fields[(string)$name] = $field;
            }
            unset($field);
            unset($node[$name]);
        }
        $mirror = new self($type, $path, $fields);
        $mirror->slots = self::packedSlots($slots);
        $mirror->readback = true;
        unset($mirror->fields['type'], $mirror->fields['value'], $mirror->fields['pos']);

        return $mirror;
    }

    /**
     * A text node made by the comparison, as a probe's stand-in; it has no path into a tree.
     */
    public static function text(string $value): self
    {
        return new self(NodeType::Text->value, '', ['type' => NodeType::Text, 'value' => $value]);
    }

    /**
     * A node `type` made by the comparison around the nodes `children`.
     *
     * @param \MarkupCarve\Carve\Ast\NodeType $type
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $children
     */
    public static function of(NodeType $type, array $children): self
    {
        $node = new self($type->value, '', ['type' => $type]);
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
     * @return array<string, list<\MarkupCarve\Carve\Writer\Check\Node>>
     */
    public function slotLists(): array
    {
        return $this->slots instanceof self ? ['children' => [$this->slots]] : $this->slots;
    }

    /**
     * @return list<\MarkupCarve\Carve\Writer\Check\Node>|null
     */
    public function slot(string $name): ?array
    {
        return $this->slots instanceof self ? ($name === 'children' ? [$this->slots] : null) : ($this->slots[$name] ?? null);
    }

    public function hasSlot(string $name): bool
    {
        return $this->slots instanceof self ? $name === 'children' : isset($this->slots[$name]);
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
        return $this->hasSlot('children') || array_key_exists('children', $this->writtenTree ?? $this->fields);
    }

    public function field(string $name): mixed
    {
        if ($this->readback) {
            return $this->fieldMap()[$name] ?? null;
        }

        return ($this->writtenTree ?? $this->fields)[$name] ?? null;
    }

    public function string(string $name): ?string
    {
        $value = $this->field($name);

        return is_string($value) ? $value : null;
    }

    /**
     * Scalar fields for a comparison that enumerates them.
     *
     * @return array<string, mixed>
     */
    public function fieldMap(): array
    {
        if ($this->readback) {
            $fields = $this->fields;
            $fields['type'] = $this->kind ?? $this->type;
            if ($this->value !== null) {
                $fields['value'] = $this->value;
            }
            if ($this->start !== null && $this->end !== null) {
                $fields['pos'] = $this->start << 32 | $this->end;
            }

            return $fields;
        }
        if ($this->writtenTree === null) {
            return $this->fields;
        }
        $fields = $this->writtenTree;
        foreach ($this->slotLists() as $name => $_) {
            unset($fields[$name]);
        }

        return $fields;
    }

    public function isBreak(): bool
    {
        return $this->kind === NodeType::SoftBreak || $this->kind === NodeType::HardBreak;
    }

    /**
     * The array node this node mirrors (positions included).
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        if ($this->writtenTree !== null) {
            return $this->writtenTree;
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
     * Sets `line` and `column` of this node and every node below it from their start offsets in `$source`.
     */
    public function place(string $source): void
    {
        $starts = [0];
        for ($at = strpos($source, "\n"); $at !== false; $at = strpos($source, "\n", $at + 1)) {
            $starts[] = $at + 1;
        }
        // The last offset measured, with its line and column: a column counts from there, not from the line start.
        [$last, $line, $column] = [0, 0, 1];
        $pending = [$this];
        while (($node = array_pop($pending)) !== null) {
            if ($node->start !== null) {
                $low = 0;
                $high = count($starts) - 1;
                while ($low < $high) {
                    $middle = ($low + $high + 1) >> 1;
                    if ($starts[$middle] <= $node->start) {
                        $low = $middle;
                    } else {
                        $high = $middle - 1;
                    }
                }
                if ($low !== $line) {
                    [$last, $line, $column] = [$starts[$low], $low, 1];
                }
                $column += self::characters($source, $last, $node->start);
                $last = $node->start;
                $node->line = $low + 1;
                $node->column = $column;
            }
            foreach ($node->slotLists() as $list) {
                array_push($pending, ...$list);
            }
        }
    }

    /**
     * The characters from `$from` to `$to`, negative where `$to` is first.
     */
    private static function characters(string $source, int $from, int $to): int
    {
        return $to < $from
            ? -(int)mb_strlen(substr($source, $to, $from - $to), 'UTF-8')
            : (int)mb_strlen(substr($source, $from, $to - $from), 'UTF-8');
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
