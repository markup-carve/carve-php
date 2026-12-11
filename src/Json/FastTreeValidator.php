<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Json;

use Closure;
use stdClass;
use function array_key_exists;
use function count;
use function in_array;
use function is_array;
use function is_bool;
use function is_float;
use function is_int;
use function is_string;

/**
 * Internal engine type.
 *
 * @internal
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 */
final class FastTreeValidator
{
    /**
     * @var array<string, true>
     */
    private const DOCUMENT_TYPE = ['document' => true];

    /**
     * The common text node.
     *
     * @var array<string, true>
     */
    private const TEXT_TYPE = ['text' => true];

    /**
     * The common break node.
     *
     * @var array<string, true>
     */
    private const BREAK_TYPE = ['soft_break' => true];

    /**
     * The node with a mode exclusion.
     *
     * @var array<string, true>
     */
    private const SNIPPET_USE_TYPE = ['snippet_use' => true];

    /**
     * @var array<string, true>
     */
    private const ROLE_PARAGRAPH = ['paragraph' => true];

    /**
     * These node definitions require only `type` and `children`. A paragraph's conditional role rule does not apply
     * when it has only those fields.
     *
     * @var array<string, true>
     */
    private const CHILDREN_ONLY = [
        'paragraph' => true,
        'strong' => true,
        'emphasis' => true,
        'block_quote' => true,
        'div' => true,
        'list_item' => true,
        'table_head' => true,
        'table_body' => true,
        'table_foot' => true,
        'table_row' => true,
        'cell_paragraph' => true,
    ];

    private SchemaValidator $fallback;

    /**
     * @var array<int, array<string, true>|null>
     */
    private array $nodeLists = [];

    /**
     * @var \Closure(\stdClass, string): void|null
     */
    private ?Closure $arrayVisit = null;

    private bool $unsafeNumber = false;

    public function __construct(private stdClass $schema)
    {
        $this->fallback = new SchemaValidator($schema);
    }

    public function valid(mixed $value): bool
    {
        if (!$value instanceof stdClass) {
            return false;
        }
        if (($value->type ?? null) === 'document') {
            return $this->node($value);
        }
        if (!isset($value->document) || !$value->document instanceof stdClass || ($value->document->type ?? null) !== 'document') {
            return false;
        }
        $envelope = $this->envelopeSchema();

        return $envelope !== null && $this->object($value, $envelope, 'document');
    }

    /**
     * The same schema fast path for an internal tree producer that already has the JSON object in PHP array form.
     * A value requiring the general validator is converted only for that rule.
     *
     * @param array<string, DecodedValue> $value
     * @param \Closure|null $visit
     */
    public function validArray(array $value, ?Closure $visit = null): bool
    {
        if (!is_string($value['type'] ?? null) || !isset(self::DOCUMENT_TYPE[$value['type']])) {
            return false;
        }
        $this->unsafeNumber = false;
        $this->arrayVisit = $visit;
        try {
            return $this->node($value);
        } finally {
            $this->arrayVisit = null;
        }
    }

    public function hasUnsafeNumber(): bool
    {
        return $this->unsafeNumber;
    }

    private function envelopeSchema(): ?stdClass
    {
        foreach ($this->schema->oneOf ?? [] as $branch) {
            if ($branch instanceof stdClass && isset($branch->properties->document)) {
                return $branch;
            }
        }

        return null;
    }

    /**
     * @param \stdClass|array<array-key, DecodedValue> $node
     * @param string $path
     */
    private function node(stdClass|array $node, string $path = ''): bool
    {
        if (is_array($node)) {
            if (is_string($node['type'] ?? null) && isset(self::TEXT_TYPE[$node['type']]) && $this->plainTextArray($node)) {
                return true;
            }
            if (is_string($node['type'] ?? null) && isset(self::BREAK_TYPE[$node['type']]) && $this->plainBreakArray($node)) {
                return true;
            }
            $node = (object)$node;
        }
        $type = $node->type ?? null;
        if ($type === 'text' && $this->plainText($node)) {
            return true;
        }
        if ($type === 'soft_break' && $this->plainBreak($node)) {
            return true;
        }
        if (!is_string($type) || !isset($this->schema->{'$defs'}->{$type})) {
            return false;
        }
        $definition = $this->schema->{'$defs'}->{$type};
        if (!$definition instanceof stdClass) {
            return false;
        }
        if (($definition->properties->type->const ?? null) !== $type) {
            return false;
        }
        $simple = $this->simpleChildren($node, $definition, $path);
        if ($simple === false || ($simple === null && !$this->object($node, $definition, null, $path))) {
            return false;
        }
        if ($this->arrayVisit !== null) {
            ($this->arrayVisit)($node, $path);
        }

        return true;
    }

    private function simpleChildren(stdClass $node, stdClass $definition, string $path): ?bool
    {
        if (
            !is_string($node->type ?? null) || !isset(self::CHILDREN_ONLY[$node->type])
            || count(get_object_vars($node)) !== 2 || !isset($node->children)
        ) {
            return null;
        }

        $properties = $definition->properties ?? null;
        $rule = $properties instanceof stdClass ? $properties->children ?? null : null;

        return $rule instanceof stdClass ? $this->property($node->children, $rule, $path . '/children') : false;
    }

    private function plainText(stdClass $node): bool
    {
        $count = count(get_object_vars($node));

        return is_string($node->value ?? null)
            && ($count === 2 || ($count === 3 && isset($node->pos) && $this->position($node->pos)));
    }

    /**
     * The common text shape without a temporary object.
     *
     * @param array<array-key, DecodedValue> $node
     */
    private function plainTextArray(array $node): bool
    {
        $count = count($node);

        return is_string($node['value'] ?? null)
            && ($count === 2 || ($count === 3 && isset($node['pos']) && $this->position($node['pos'])));
    }

    private function plainBreak(stdClass $node): bool
    {
        $count = count(get_object_vars($node));

        return $count === 1 || ($count === 2 && isset($node->pos) && $this->position($node->pos));
    }

    /**
     * The common break shape without a temporary object.
     *
     * @param array<array-key, DecodedValue> $node
     */
    private function plainBreakArray(array $node): bool
    {
        $count = count($node);

        return $count === 1 || ($count === 2 && isset($node['pos']) && $this->position($node['pos']));
    }

    private function object(stdClass $value, stdClass $schema, ?string $nodeField = null, string $path = ''): bool
    {
        $properties = get_object_vars($value);
        if (!self::required($properties, $schema)) {
            return false;
        }
        foreach ($properties as $name => $item) {
            if (!isset($schema->properties->{$name})) {
                return false;
            }
            $rule = $schema->properties->{$name};
            if ($name === $nodeField) {
                if (!($item instanceof stdClass || is_array($item)) || !$this->node($item, $path . '/' . $name)) {
                    return false;
                }
            } elseif ($name === 'pos') {
                if (!$this->position($item)) {
                    return false;
                }
            } elseif ($name === 'segments') {
                if (!is_array($item) || !array_is_list($item)) {
                    return false;
                }
                foreach ($item as $segment) {
                    if (!$this->position($segment)) {
                        return false;
                    }
                }
            } elseif (!$rule instanceof stdClass || !$this->property($item, $rule, $path . '/' . $name)) {
                return false;
            }
        }

        return $this->combinators($value, $schema);
    }

    /**
     * @param array<string, mixed> $properties
     * @param \stdClass $schema
     */
    private static function required(array $properties, stdClass $schema): bool
    {
        foreach ($schema->required ?? [] as $name) {
            if (!array_key_exists($name, $properties)) {
                return false;
            }
        }
        foreach ($schema->dependentRequired ?? [] as $name => $needs) {
            if (array_key_exists($name, $properties)) {
                foreach ($needs as $need) {
                    if (!array_key_exists($need, $properties)) {
                        return false;
                    }
                }
            }
        }

        return true;
    }

    private function combinators(stdClass $value, stdClass $schema): bool
    {
        // A role paragraph's conditional schema inspects its children. The common paragraph without a role only
        // needs its scalar condition, so avoid materializing children for it.
        if (isset($value->role) && is_string($value->type ?? null) && isset(self::ROLE_PARAGRAPH[$value->type])) {
            $value = $this->decodedObject(get_object_vars($value));
        }
        foreach ($schema->allOf ?? [] as $rule) {
            if (!$rule instanceof stdClass) {
                return false;
            }
            if ($this->unmetCondition($value, $rule)) {
                continue;
            }
            if (!$this->fallback->valid($value, $rule)) {
                return false;
            }
        }
        if (isset($schema->if) || isset($schema->oneOf) || isset($schema->anyOf) || isset($schema->not)) {
            return $this->fallback->valid($value, $schema);
        }

        return true;
    }

    private function unmetCondition(stdClass $value, stdClass $rule): bool
    {
        $condition = $rule->if ?? null;
        if (!$condition instanceof stdClass || !is_array($condition->required ?? null) || isset($rule->else)) {
            return false;
        }
        foreach ($condition->required as $name) {
            if (is_string($name) && !property_exists($value, $name)) {
                return true;
            }
        }

        return false;
    }

    private function property(mixed $value, stdClass $rule, string $path = ''): bool
    {
        $reference = $rule->{'$ref'} ?? null;
        if ($this->arrayVisit !== null && is_string($reference) && str_starts_with($reference, '#/$defs/')) {
            return (is_array($value) || $value instanceof stdClass)
                && $this->referencedNode($value, $reference, $path);
        }
        if (($rule->type ?? null) === 'array' && isset($rule->items)) {
            $types = $rule->items instanceof stdClass ? $this->nodeTypes($rule->items) : null;
            if ($types !== null) {
                if (
                    !is_array($value) || !array_is_list($value)
                    || (isset($rule->minItems) && count($value) < $rule->minItems)
                    || (isset($rule->maxItems) && count($value) > $rule->maxItems)
                ) {
                    return false;
                }
                foreach ($value as $at => $item) {
                    if (
                        !($item instanceof stdClass || is_array($item)) || !$this->nodeListItem(
                            $item,
                            $types,
                            $rule->items,
                            $path . '/' . $at,
                        )
                    ) {
                        return false;
                    }
                }

                return true;
            }
        }
        if ($this->arrayVisit !== null && $this->unsafeNumberIn($value)) {
            $this->unsafeNumber = true;
        }
        $simple = false;
        if ($this->simple($value, $rule, $simple)) {
            return $simple;
        }

        return $this->fallback->valid(is_array($value) ? $this->decodedCopy($value) : $value, $rule);
    }

    /**
     * Visit a node in a single-node property, such as a caption, after checking its declared node type.
     *
     * @param \stdClass|array<array-key, DecodedValue> $value
     * @param string $reference
     * @param string $path
     */
    private function referencedNode(stdClass|array $value, string $reference, string $path): bool
    {
        $type = is_array($value) ? $value['type'] ?? null : $value->type ?? null;

        return is_string($type) && $type === substr($reference, 8) && $this->node($value, $path);
    }

    /**
     * The current JSON encoder sends these numbers to the shared binary64 check. Child-node lists are visited by
     * `node()` instead, so nested values are scanned only once.
     *
     * @param DecodedValue $value
     */
    private function unsafeNumberIn($value): bool
    {
        if (is_float($value)) {
            return true;
        }
        if (is_int($value)) {
            return $value > 9007199254740992 || $value < -9007199254740992;
        }
        if (!is_array($value) && !$value instanceof stdClass) {
            return false;
        }
        $pending = [$value];
        while ($pending !== []) {
            $current = array_pop($pending);
            $fields = $current instanceof stdClass ? get_object_vars($current) : $current;
            foreach ($fields as $item) {
                if (is_float($item) || (is_int($item) && ($item > 9007199254740992 || $item < -9007199254740992))) {
                    return true;
                }
                if (is_array($item) || $item instanceof stdClass) {
                    $pending[] = $item;
                }
            }
        }

        return false;
    }

    /**
     * @param \stdClass|array<array-key, DecodedValue> $item
     * @param array<string, true> $types
     * @param \stdClass $rule
     * @param string $path
     */
    private function nodeListItem(stdClass|array $item, array $types, stdClass $rule, string $path): bool
    {
        $type = is_array($item) ? $item['type'] ?? null : $item->type ?? null;
        if (is_array($item) && is_string($type) && isset(self::TEXT_TYPE[$type]) && isset($types['text']) && $this->plainTextArray($item)) {
            return true;
        }
        if (
            is_array($item) && is_string($type) && isset(self::BREAK_TYPE[$type])
            && isset($types['soft_break']) && $this->plainBreakArray($item)
        ) {
            return true;
        }

        return is_string($type) && isset($types[$type])
            && $this->allowedMode($item, $type, $rule) && $this->node($item, $path);
    }

    /**
     * @param array<array-key, DecodedValue> $value
     *
     * @return \stdClass|list<DecodedValue>
     */
    private function decodedCopy(array $value): stdClass|array
    {
        if (array_is_list($value)) {
            $out = [];
            foreach ($value as $item) {
                $out[] = is_array($item) ? $this->decodedCopy($item) : $item;
            }

            return $out;
        }

        return $this->decodedObject($value);
    }

    /**
     * @param array<array-key, DecodedValue> $value
     */
    private function decodedObject(array $value): stdClass
    {
        $out = new stdClass();
        foreach ($value as $key => $item) {
            $out->{$key} = is_array($item) ? $this->decodedCopy($item) : $item;
        }

        return $out;
    }

    /**
     * @param mixed $value
     * @param \stdClass $rule
     * @param bool $result
     */
    private function simple(mixed $value, stdClass $rule, bool &$result): bool
    {
        foreach (get_object_vars($rule) as $key => $_) {
            if (
                !in_array($key, [
                    'type', 'const', 'enum', 'pattern', 'minLength', 'minimum', 'maximum', 'exclusiveMinimum', '$comment', 'description',
                ], true)
            ) {
                return false;
            }
        }
        $result = true;
        if (isset($rule->type)) {
            $result = match ($rule->type) {
                'string' => is_string($value),
                'integer' => is_int($value) || (is_float($value) && floor($value) === $value),
                'number' => is_int($value) || is_float($value),
                'boolean' => is_bool($value),
                'null' => $value === null,
                default => false,
            };
        }
        if ($result && property_exists($rule, 'const')) {
            $result = $value === $rule->const;
        }
        if ($result && isset($rule->enum)) {
            $result = in_array($value, $rule->enum, true);
        }
        if ($result && is_string($value)) {
            $result = (!isset($rule->minLength) || mb_strlen($value) >= $rule->minLength)
                && (!isset($rule->pattern) || preg_match(SchemaValidator::regex($rule->pattern), $value) === 1);
        }
        if ($result && (is_int($value) || is_float($value))) {
            $result = (!isset($rule->minimum) || $value >= $rule->minimum)
                && (!isset($rule->maximum) || $value <= $rule->maximum)
                && (!isset($rule->exclusiveMinimum) || $value > $rule->exclusiveMinimum);
        }

        return true;
    }

    /**
     * @return array<string, true>|null
     */
    private function nodeTypes(stdClass $items): ?array
    {
        $id = spl_object_id($items);
        if (array_key_exists($id, $this->nodeLists)) {
            return $this->nodeLists[$id];
        }
        $branches = $items->oneOf ?? [$items];
        $types = [];
        if (!is_array($branches)) {
            return $this->nodeLists[$id] = null;
        }
        foreach ($branches as $branch) {
            if (!$branch instanceof stdClass) {
                return $this->nodeLists[$id] = null;
            }
            $ref = $branch->{'$ref'} ?? null;
            if (!is_string($ref) || !str_starts_with($ref, '#/$defs/')) {
                return $this->nodeLists[$id] = null;
            }
            $type = substr($ref, 8);
            if (($this->schema->{'$defs'}->{$type}->properties->type->const ?? null) !== $type || isset($types[$type])) {
                return $this->nodeLists[$id] = null;
            }
            $types[$type] = true;
        }

        return $this->nodeLists[$id] = $types;
    }

    /**
     * Check the snippet-use exclusion for either decoded representation.
     *
     * @param \stdClass|array<array-key, DecodedValue> $node
     * @param string $type
     * @param \stdClass $items
     */
    private function allowedMode(stdClass|array $node, string $type, stdClass $items): bool
    {
        if (!isset($items->not) || !isset(self::SNIPPET_USE_TYPE[$type])) {
            return true;
        }

        $mode = is_array($node) ? $node['mode'] ?? null : $node->mode ?? null;

        return $mode !== ($items->not->properties->mode->const ?? null);
    }

    private function position(mixed $value): bool
    {
        if (is_array($value) && !array_is_list($value)) {
            $value = (object)$value;
        }
        if (!$value instanceof stdClass) {
            return false;
        }
        $fields = get_object_vars($value);
        if ($this->arrayVisit !== null && $this->unsafeNumberIn($fields)) {
            $this->unsafeNumber = true;
        }
        foreach (['startLine', 'endLine', 'startColumn', 'endColumn', 'startOffset', 'endOffset'] as $name) {
            if (
                !array_key_exists($name, $fields) || !(is_int($fields[$name])
                || (is_float($fields[$name]) && floor($fields[$name]) === $fields[$name]))
                || $fields[$name] < (str_ends_with($name, 'Offset') ? 0 : 1)
            ) {
                return false;
            }
        }

        return count($fields) === 6 || (count($fields) === 7 && isset($fields['file']) && is_string($fields['file']));
    }
}
