<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Json;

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
 */
final class FastTreeValidator
{
    private SchemaValidator $fallback;

    /**
     * @var array<int, array<string, true>|null>
     */
    private array $nodeLists = [];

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

    private function envelopeSchema(): ?stdClass
    {
        foreach ($this->schema->oneOf ?? [] as $branch) {
            if ($branch instanceof stdClass && isset($branch->properties->document)) {
                return $branch;
            }
        }

        return null;
    }

    private function node(stdClass $node): bool
    {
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
        if (($definition->properties->type->const ?? null) !== $type) {
            return false;
        }

        return $this->object($node, $definition);
    }

    private function plainText(stdClass $node): bool
    {
        $count = count(get_object_vars($node));

        return is_string($node->value ?? null)
            && ($count === 2 || ($count === 3 && isset($node->pos) && $this->position($node->pos)));
    }

    private function plainBreak(stdClass $node): bool
    {
        $count = count(get_object_vars($node));

        return $count === 1 || ($count === 2 && isset($node->pos) && $this->position($node->pos));
    }

    private function object(stdClass $value, stdClass $schema, ?string $nodeField = null): bool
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
                if (!$item instanceof stdClass || !$this->node($item)) {
                    return false;
                }
            } elseif ($name === 'pos') {
                if (!$this->position($item)) {
                    return false;
                }
            } elseif ($name === 'segments') {
                if (!is_array($item)) {
                    return false;
                }
                foreach ($item as $segment) {
                    if (!$this->position($segment)) {
                        return false;
                    }
                }
            } elseif (!$this->property($item, $rule)) {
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
        foreach ($schema->allOf ?? [] as $rule) {
            if (!$this->fallback->valid($value, $rule)) {
                return false;
            }
        }
        if (isset($schema->if) || isset($schema->oneOf) || isset($schema->anyOf) || isset($schema->not)) {
            return $this->fallback->valid($value, $schema);
        }

        return true;
    }

    private function property(mixed $value, stdClass $rule): bool
    {
        if (($rule->type ?? null) === 'array' && isset($rule->items)) {
            $types = $this->nodeTypes($rule->items);
            if ($types !== null) {
                if (
                    !is_array($value) || (isset($rule->minItems) && count($value) < $rule->minItems)
                    || (isset($rule->maxItems) && count($value) > $rule->maxItems)
                ) {
                    return false;
                }
                foreach ($value as $item) {
                    if (
                        !$item instanceof stdClass || !is_string($item->type ?? null) || !isset($types[$item->type])
                        || !$this->allowedMode($item, $rule->items) || !$this->node($item)
                    ) {
                        return false;
                    }
                }

                return true;
            }
        }
        $simple = false;
        if ($this->simple($value, $rule, $simple)) {
            return $simple;
        }

        return $this->fallback->valid($value, $rule);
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
        foreach ($branches as $branch) {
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

    private function allowedMode(stdClass $node, stdClass $items): bool
    {
        if (!isset($items->not) || ($node->type ?? null) !== 'snippet_use') {
            return true;
        }

        return ($node->mode ?? null) !== ($items->not->properties->mode->const ?? null);
    }

    private function position(mixed $value): bool
    {
        if (!$value instanceof stdClass) {
            return false;
        }
        $fields = get_object_vars($value);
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
