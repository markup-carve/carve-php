<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use BackedEnum;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\HardBreak;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Ast\Value\Position;
use MarkupCarve\Carve\Inline\Chars;

/**
 * The writer's one read layer over a readonly node. Stateless: `State::$read` holds the one a write uses. What the
 * producer decides per walk (an abbreviation `expansion` dropped past the expansion budget, a render view's `origin`)
 * stays with the producer.
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 *
 * @internal
 */
final class NodeRead
{
    use NodeReadBlocks;
    use NodeReadEdit;
    use NodeReadInline;
    use NodeReadPlan;
    use NodeReadTables;
    use NodeReadWrite;

    /**
     * The kind of each node class read so far.
     *
     * @var array<class-string<\MarkupCarve\Carve\Ast\Node>, \MarkupCarve\Carve\Ast\NodeType>
     */
    private array $kinds = [];

    public function isPlainEmptyParagraph(?Node $node): bool
    {
        return $node instanceof Paragraph && $node->attrs === null && $node->caption === null
            && $node->id === null && $node->role === null && $node->metadata === null
            && $node->lang === null && $node->dir === null
            && count($node->children) === 1 && $node->children[0] instanceof Text && $node->children[0]->value === '';
    }

    public function kind(?Node $node): ?NodeType
    {
        return $node === null ? null : $this->kinds[$node::class] ??= $node->type();
    }

    /**
     * The characters at an inline node's written boundaries that can affect a bare highlight pair next to it.
     *
     * @return array{string, string}
     */
    public function pairBoundary(?Node $node): array
    {
        if ($node === null) {
            return ['', ''];
        }
        $type = $this->kind($node);
        if ($type === NodeType::Autolink) {
            return ['<', BraceBlock::of($node) === '' ? '>' : '}'];
        }
        if ($type === NodeType::Xref) {
            return ['<', '>'];
        }
        if ($type === NodeType::Image || $type === NodeType::LiteralInline) {
            return ['!', ''];
        }
        if ($type === NodeType::SmartPunctuation || $type === NodeType::CitationGroup) {
            $source = $type === NodeType::SmartPunctuation ? $this->source($node) ?? '' : $this->string($node, 'raw') ?? '';
            $last = $type === NodeType::CitationGroup && BraceBlock::of($node) !== '' ? '}' : substr($source, -1);

            return [$source[0] ?? '', $last];
        }

        return ['', ''];
    }

    public function is(?Node $node, NodeType $kind): bool
    {
        return $node !== null && ($this->kinds[$node::class] ??= $node->type()) === $kind;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node|null $node
     * @param array<\MarkupCarve\Carve\Ast\NodeType> $kinds
     */
    public function isAny(?Node $node, array $kinds): bool
    {
        return $node !== null && in_array($this->kinds[$node::class] ??= $node->type(), $kinds, true);
    }

    /**
     * The children, null where the node has none to hold.
     *
     * @return array<int, \MarkupCarve\Carve\Ast\Node>|null
     */
    public function children(?Node $node): ?array
    {
        $children = $node->children ?? null;
        if (!is_array($children)) {
            return null;
        }

        /** @var array<int, \MarkupCarve\Carve\Ast\Node> $children */
        return $children;
    }

    /**
     * The children, an empty list where the node has none.
     *
     * @return array<int, \MarkupCarve\Carve\Ast\Node>
     */
    public function childList(?Node $node): array
    {
        $children = $node->children ?? null;

        /** @var array<int, \MarkupCarve\Carve\Ast\Node> */
        return is_array($children) ? $children : [];
    }

    /**
     * The node at `$path`.
     */
    public function at(Node $tree, string $path): ?Node
    {
        $at = $tree;
        foreach (array_slice(explode('/', $path), 1) as $step) {
            $at = is_array($at) ? $at[$step] ?? null : (is_object($at) ? $at->{$step} ?? null : null);
        }

        return $at instanceof Node ? $at : null;
    }

    /**
     * The key of a definition or a reference as the reader compares it, null where the node carries none.
     */
    public function foldedKey(Node $node): ?string
    {
        $key = $this->string($node, 'key');

        return $key === null ? null : Chars::fold($key);
    }

    /**
     * The source position of a readonly node, null where it carries none.
     */
    public function pos(Node $node): ?Position
    {
        $pos = $node->pos ?? null;

        return $pos instanceof Position ? $pos : null;
    }

    /**
     * The `value` of a text-like node, empty where it has none.
     */
    public function value(?Node $node): string
    {
        $value = $node->value ?? null;

        return is_string($value) ? $value : '';
    }

    /**
     * The `name` of a node (a snippet, an extension, a symbol).
     */
    public function name(?Node $node): ?string
    {
        $value = $node->name ?? null;

        return is_string($value) ? $value : null;
    }

    /**
     * The authored `form` of a node.
     */
    public function form(?Node $node): ?string
    {
        return $this->stringOf($node->form ?? null);
    }

    /**
     * The `source` of a node where it is a string.
     */
    public function source(?Node $node): ?string
    {
        $value = $node->source ?? null;

        return is_string($value) ? $value : null;
    }

    /**
     * The `alt` text of a node.
     */
    public function alt(?Node $node): ?string
    {
        $value = $node->alt ?? null;

        return is_string($value) ? $value : null;
    }

    public function string(?Node $node, string $field): ?string
    {
        // `stringOf()` inline: this runs for most fields the writer reads.
        $value = $node->{$field} ?? null;

        return is_string($value) ? $value : ($value instanceof BackedEnum ? (string)$value->value : null);
    }

    public function int(?Node $node, string $field): ?int
    {
        $value = $node->{$field} ?? null;

        return is_int($value) ? $value : null;
    }

    public function bool(?Node $node, string $field): ?bool
    {
        $value = $node->{$field} ?? null;

        return is_bool($value) ? $value : null;
    }

    /**
     * Whether the node holds a non-null `$field`.
     */
    public function has(?Node $node, string $field): bool
    {
        return isset($node->{$field});
    }

    /**
     * Whether the node holds a non-null value in one of `$fields`.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param array<string> $fields
     */
    public function hasAny(Node $node, array $fields): bool
    {
        foreach ($fields as $field) {
            if (isset($node->{$field})) {
                return true;
            }
        }

        return false;
    }

    /**
     * The names of `$fields` the node holds a non-null value in, in the order of `$fields`.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param array<string> $fields
     *
     * @return array<string>
     */
    public function setFields(Node $node, array $fields): array
    {
        $set = [];
        foreach ($fields as $field) {
            if (isset($node->{$field})) {
                $set[] = $field;
            }
        }

        return $set;
    }

    /**
     * Whether every field of the node is a scalar or an enum case: no attributes, nodes, lists or value objects.
     */
    public function scalarOnly(Node $node): bool
    {
        // Generated nodes hold public properties only, so the cast keys them by name, without access checks.
        foreach ((array)$node as $field) {
            if (is_array($field) || (is_object($field) && !$field instanceof BackedEnum)) {
                return false;
            }
        }

        return true;
    }

    /**
     * A node held in `$field` (a caption, a term), null where there is none.
     */
    public function node(?Node $node, string $field): ?Node
    {
        $value = $node->{$field} ?? null;

        return $value instanceof Node ? $value : null;
    }

    /**
     * A list of nodes held in `$field` (a title, a body), null where there is none.
     *
     * @return array<int, \MarkupCarve\Carve\Ast\Node>|null
     */
    public function nodes(?Node $node, string $field): ?array
    {
        $value = $node->{$field} ?? null;
        if (!is_array($value) || ($value !== [] && !array_is_list($value))) {
            return null;
        }

        /** @var array<int, \MarkupCarve\Carve\Ast\Node> $value */
        return $value;
    }

    /**
     * The value of `$field`, an enum case as its schema value: the one read of a field by a computed name.
     *
     * @return DecodedValue
     */
    public function field(?Node $node, string $field): mixed
    {
        $value = $node->{$field} ?? null;

        return $value instanceof BackedEnum ? $value->value : $value;
    }

    /**
     * The fields of a node or a value object by name, or the entries of a list or map, each enum case as its schema
     * value. A readonly node gives its public properties, with null for the unset ones.
     *
     * @param object|array<DecodedValue> $node
     *
     * @return array<DecodedValue>
     */
    public function fields(object|array $node): array
    {
        // Generated nodes and value objects hold public properties only, so the cast keys them by name.
        $fields = is_array($node) ? $node : (array)$node;
        foreach ($fields as $name => $value) {
            if ($value instanceof BackedEnum) {
                $fields[$name] = $value->value;
            }
        }

        return $fields;
    }

    /**
     * A field value read as a string: a string as it is, an enum case as its schema value, anything else null.
     *
     * @param DecodedValue $value
     */
    public function stringOf(mixed $value): ?string
    {
        return is_string($value) ? $value : ($value instanceof BackedEnum ? (string)$value->value : null);
    }

    /**
     * @return list<\MarkupCarve\Carve\Ast\Node>
     */
    public function leafChildren(Node $leaf): array
    {
        $children = array_values($this->childList($leaf));
        $end = $this->leafEnd($children);

        return $end === count($children) ? $children : array_slice($children, 0, $end);
    }

    /**
     * C2-W-151: a blank run after a final break vanishes before spelling and comparison.
     * A run of only empty nodes still needs its C2-W-117 loss diagnostic.
     *
     * @param list<\MarkupCarve\Carve\Ast\Node> $children
     */
    public function leafEnd(array $children): int
    {
        $end = count($children);
        $blank = false;
        while ($end > 0) {
            $last = $children[$end - 1];
            if (!$last instanceof Text || trim($last->value, " \t") !== '' || $this->hasAny($last, LineEndBlanks::KEEPING_FIELDS)) {
                break;
            }
            $blank = $blank || $last->value !== '';
            $end--;
        }

        return $blank && ($children[$end - 1] ?? null) instanceof HardBreak ? $end : count($children);
    }

    /**
     * The name that a node is written as, which ends in a character of the text's line (C2-I-047), or an empty string.
     */
    public function writtenName(Node $node): string
    {
        $name = match ($this->kind($node)) {
            NodeType::Mention => 'target',
            NodeType::Tag => 'name',
            NodeType::Abbreviation => 'key',
            default => null,
        };

        return $name === null || $this->hasAny($node, ['attrs', 'lang', 'dir']) ? '' : $this->string($node, $name) ?? '';
    }
}
