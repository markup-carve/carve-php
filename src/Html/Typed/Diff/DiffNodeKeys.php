<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed\Diff;

use BackedEnum;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\IncludeNode;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Ast\Value\JsonValue;
use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Json\DeepJson;
use MarkupCarve\Carve\Json\TreeEncoder;
use MarkupCarve\Carve\Json\TreeNumbers;
use WeakMap;

/**
 * C2-A-161 keys of readonly nodes for the diff: two nodes have one key exactly when their tree JSON, without
 * positions, segments, source length and generated ids, is the same. The shallow key also leaves out child lists and
 * the value of a text node, for the gap pairing of C2-H-220. A key is a digest of the node's fields and its children's
 * keys, kept per node.
 *
 * @internal
 */
final class DiffNodeKeys
{
    /**
     * Fields that never make a change (C2-A-161, C2-A-162), at any depth.
     *
     * @var array<string, true>
     */
    private const IGNORED = ['pos' => true, 'segments' => true, 'srcByteLength' => true, 'generatedId' => true];

    /**
     * What an edit may change of an element without changing its content.
     *
     * @var array<string, true>
     */
    private const PRESENTATION = ['attrs' => true, 'lang' => true, 'dir' => true, 'metadata' => true];

    /**
     * Child lists the shallow key leaves out, at any depth.
     *
     * @var array<string, true>
     */
    private const CHILD_SLOTS = [
        'children' => true,
        'fallback' => true,
        'title' => true,
        'short' => true,
        'prefix' => true,
        'suffix' => true,
    ];

    /**
     * @var \WeakMap<\MarkupCarve\Carve\Ast\Node, string>
     */
    private WeakMap $deep;

    /**
     * @var \WeakMap<\MarkupCarve\Carve\Ast\Node, string>
     */
    private WeakMap $shallow;

    /**
     * Whether a list that was read so far holds an expanded include.
     */
    private bool $foundIncludes = false;

    /**
     * @param bool $contentOnly Whether attributes, language, direction and metadata make no change either.
     * @param bool $joinsTexts Whether adjacent texts read as one, as in a tree a profile rewrote.
     * @param bool $placesIncludes Whether an expanded include reads as its blocks, as the render writes it.
     * @param bool $keepsIncludes Whether the blocks of an expanded include read as part of that include.
     */
    public function __construct(
        private readonly bool $contentOnly = false,
        private readonly bool $joinsTexts = false,
        private readonly bool $placesIncludes = false,
        private readonly bool $keepsIncludes = false,
    ) {
        $this->deep = new WeakMap();
        $this->shallow = new WeakMap();
    }

    public function equal(Node $a, Node $b): bool
    {
        return $a === $b || $this->key($a, true) === $this->key($b, true);
    }

    /**
     * Whether two nodes are equal and their included blocks stand in the same includes. Blocks that differ in place differ
     * with their includes too, so only equal trees with an include are read a second time.
     */
    public function equalInFiles(Node $a, Node $b): bool
    {
        return $this->equal($a, $b)
            && (!$this->foundIncludes || (new self($this->contentOnly, $this->joinsTexts, keepsIncludes: true))->equal($a, $b));
    }

    /**
     * Equal nodes, as `equal()` reads them, share this key.
     */
    public function identity(Node $node): string
    {
        return $this->key($node, true);
    }

    public function compatible(Node $a, Node $b): bool
    {
        return $a->type() === $b->type() && $this->key($a, false) === $this->key($b, false);
    }

    /**
     * Whether no slot but the child list differs, such as the slots and the fallback of an extension node.
     */
    public function sameBesideChildren(Node $a, Node $b): bool
    {
        return $this->nodeText($a, true, false) === $this->nodeText($b, true, false);
    }

    /**
     * Whether two nodes differ below their children at most, whose kinds agree.
     */
    public function sameButContent(Node $a, Node $b): bool
    {
        return $a::class === $b::class && $this->sameBesideChildren($a, $b) && $this->childKinds($a) === $this->childKinds($b);
    }

    /**
     * @return list<class-string<\MarkupCarve\Carve\Ast\Node>>
     */
    private function childKinds(Node $node): array
    {
        return array_map(static fn (Node $child): string => $child::class, (new NodeWalker($node))->children($node));
    }

    private function key(Node $node, bool $deep): string
    {
        $memo = $deep ? $this->deep : $this->shallow;
        $key = $memo[$node] ?? null;
        if ($key !== null) {
            return $key;
        }
        $key = hash('xxh128', $this->nodeText($node, $deep), true);
        $memo[$node] = $key;

        return $key;
    }

    private function nodeText(Node $node, bool $deep, bool $children = true): string
    {
        // Generated nodes hold public properties only, so the cast keys them by name.
        $type = $node->type()->value;
        $out = 'N' . $type . '{';
        $text = !$deep && $node instanceof Text;
        $fields = (array)$node;
        $results = Tables::AST_RESULTS[$type] ?? null;
        $keyed = $results !== null && ($fields['key'] ?? null) !== null;
        foreach ($fields as $name => $value) {
            if ($value === null || (!$children && $name === 'children') || $this->skipped((string)$name, $deep, $text)) {
                continue;
            }
            if ($results !== null && $this->result($results[$name] ?? null, $keyed)) {
                continue;
            }
            // Only a field of a node: a slot of an extension may have such a name.
            if ($this->contentOnly && isset(self::PRESENTATION[$name])) {
                continue;
            }
            if ($value === [] && isset(TreeEncoder::OMIT_EMPTY[$name])) {
                continue;
            }
            $out .= $this->label((string)$name) . $this->value($value, $deep);
        }

        return $out . '}';
    }

    private function skipped(string $name, bool $deep, bool $text): bool
    {
        return isset(self::IGNORED[$name]) || (!$deep && (isset(self::CHILD_SLOTS[$name]) || ($text && $name === 'value')));
    }

    /**
     * C2-A-161, C2-A-162: a result field, such as a reference use's destination, makes no change. Span-derived cell
     * spans are compared: equal span marks give equal spans.
     */
    private function result(?string $when, bool $keyed): bool
    {
        return match ($when) {
            null, 'derived from authored span mark' => false,
            'reference use' => $keyed,
            default => true,
        };
    }

    private function label(string $name): string
    {
        return strlen($name) . ':' . $name;
    }

    /**
     * A field of a generated node or value object, or an item of one: the one place the walk reads untyped values. A
     * map drops the fields C2-A-161 ignores, as the tree JSON is compared.
     */
    private function value(mixed $value, bool $deep): string
    {
        if ($value instanceof Node) {
            return 'K' . $this->key($value, $deep);
        }
        if (is_object($value)) {
            return $this->object($value, $deep);
        }
        if (!is_array($value)) {
            return is_scalar($value) ? $this->scalar($value) : 'n';
        }
        if (($this->placesIncludes || $this->keepsIncludes) && $this->holdsInclude($value)) {
            $this->foundIncludes = true;
            $included = new IncludedBlocks();
            $value = $this->placesIncludes ? $included->of(array_values($value)) : $included->apart(array_values($value));
        }
        if ($this->joinsTexts && array_is_list($value)) {
            $value = (new JoinedTexts())->of($value);
        }
        $out = '[';
        foreach ($value as $key => $item) {
            if (is_string($key) && $this->skipped($key, $deep, false)) {
                continue;
            }
            $out .= (is_int($key) ? 'I' . $key . ';' : $this->label($key)) . $this->value($item, $deep);
        }

        return $out . ']';
    }

    /**
     * @template T
     *
     * @param array<T> $items
     */
    private function holdsInclude(array $items): bool
    {
        foreach ($items as $item) {
            if ($item instanceof IncludeNode && $item->children !== null) {
                return array_is_list($items);
            }
        }

        return false;
    }

    private function scalar(string|float|int|bool $value): string
    {
        if (is_float($value)) {
            // An integral float reads back as the integer its JSON text decodes to.
            $value = json_decode((string)(new TreeNumbers())->encode($value));
        }

        return match (true) {
            is_string($value) => 's' . $this->label($value),
            is_int($value) => 'i' . $value . ';',
            is_bool($value) => $value ? 'T' : 'F',
            default => 'f' . json_encode($value) . ';',
        };
    }

    private function attributes(Attributes $attrs, bool $deep): string
    {
        $fields = [];
        if ($attrs->id !== null) {
            $fields['id'] = $attrs->id;
        }
        if ($attrs->classes !== null && $attrs->classes !== []) {
            $fields['classes'] = $attrs->classes;
        }
        if ($attrs->keyValues !== null && $attrs->keyValues !== []) {
            $fields['keyValues'] = $attrs->keyValues;
        }

        return $this->value($fields, $deep);
    }

    private function object(object $value, bool $deep): string
    {
        if ($value instanceof BackedEnum) {
            return $this->scalar($value->value);
        }
        if ($value instanceof JsonValue) {
            // The tree JSON reads a payload as arrays, so an empty object is an empty list there.
            return 'J' . $this->label((string)(new TreeNumbers())->encode(DeepJson::decode($value->json, true), 0, DeepJson::DEPTH));
        }
        if ($value instanceof Attributes) {
            return $this->attributes($value, $deep);
        }
        // Generated value objects hold public properties only; a map keeps its entries in `items`.
        $fields = (array)$value;
        $items = $fields['items'] ?? null;
        if (count($fields) === 1 && is_array($items)) {
            return $this->value($items, $deep);
        }

        $set = [];
        foreach ($fields as $name => $field) {
            if ($field !== null) {
                $set[$name] = $field;
            }
        }

        return $this->value($set, $deep);
    }
}
