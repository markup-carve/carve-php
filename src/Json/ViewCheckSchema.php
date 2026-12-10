<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Json;

use Closure;
use MarkupCarve\Carve\Node;
use stdClass;
use function array_key_exists;
use function count;
use function in_array;
use function is_array;
use function is_bool;
use function is_int;
use function is_string;

/**
 * A cohesive part of the view check.
 *
 * @internal
 */
trait ViewCheckSchema
{
    /**
     * @return \Closure(mixed, self): bool
     */
    private static function compile(stdClass|bool $schema): Closure
    {
        if (is_bool($schema)) {
            return static fn (mixed $value, self $check): bool => $schema;
        }
        $id = spl_object_id($schema);
        if (isset(self::$compiled[$id])) {
            return self::$compiled[$id];
        }
        // A recursive schema reaches itself before its closure exists; the stand-in finds it once it does.
        self::$compiled[$id] = static fn (mixed $value, self $check): bool => self::$compiled[$id]($value, $check);
        $built = self::build(new CompiledSchema($schema));
        self::$compiled[$id] = $built;

        return $built;
    }

    /**
     * `SchemaValidator::run()` for one schema.
     *
     * @return \Closure(mixed, self): bool
     */
    private static function build(CompiledSchema $c): Closure
    {
        if ($c->kind === CompiledSchema::CONST_ONLY) {
            $const = $c->const;

            return static fn (mixed $value, self $check): bool => self::same($value, $const);
        }
        if ($c->kind === CompiledSchema::TYPE_ONLY) {
            return self::typeCheck($c->type);
        }
        $checks = [...self::valueChecks($c), ...self::combinators($c)];
        $string = self::stringRules($c);
        $number = self::numberRules($c);
        $onlyObject = $c->ref === null && $c->type === 'object' && count($checks) === 1;
        if ($onlyObject && $string === null && $number === null && !$c->arrayRules && $c->objectRules) {
            return self::objectRules($c, true);
        }
        $object = $c->objectRules ? self::objectRules($c) : null;
        $array = $c->arrayRules ? self::arrayRules($c) : null;
        if ($string === null && $number === null && $array === null && $object !== null && count($checks) <= 1) {
            return self::objectSchema($c, $checks[0] ?? null, $object);
        }

        return static function (mixed $value, self $check) use ($checks, $string, $number, $object, $array): bool {
            foreach ($checks as $one) {
                if (!$one($value, $check)) {
                    return false;
                }
            }
            if (is_string($value)) {
                return $string === null || $string($value);
            }
            if (is_int($value)) {
                return $number === null || $number($value);
            }
            if ($value instanceof Node || $value instanceof stdClass) {
                return $object === null || $object($value, $check);
            }

            return !is_array($value) || $array === null || $array($value, $check);
        };
    }

    /**
     * A schema whose only rules beside one check are object rules, as a node definition is.
     *
     * @param \MarkupCarve\Carve\Json\CompiledSchema $c
     * @param (\Closure(mixed, self): bool)|null $only
     * @param \Closure(\MarkupCarve\Carve\Node|\stdClass, self): bool $object
     *
     * @return \Closure(mixed, self): bool
     */
    private static function objectSchema(CompiledSchema $c, ?Closure $only, Closure $object): Closure
    {
        if ($only === null) {
            return static fn (mixed $value, self $check): bool => !($value instanceof Node || $value instanceof stdClass)
                || $object($value, $check);
        }
        if ($c->ref === null && $c->type === 'object') {
            return static fn (mixed $value, self $check): bool => ($value instanceof Node || $value instanceof stdClass)
                && $object($value, $check);
        }

        return static fn (mixed $value, self $check): bool => $only($value, $check)
            && (!($value instanceof Node || $value instanceof stdClass) || $object($value, $check));
    }

    /**
     * The `$ref`, `type`, `const` and `enum` checks of a schema.
     *
     * @return array<\Closure(mixed, self): bool>
     */
    private static function valueChecks(CompiledSchema $c): array
    {
        $checks = [];
        if ($c->ref !== null) {
            $checks[] = self::compile(self::resolve($c->ref));
        }
        if ($c->type !== null) {
            $checks[] = self::typeCheck($c->type);
        }
        if ($c->hasConst) {
            $const = $c->const;
            $checks[] = static fn (mixed $value, self $check): bool => self::same($value, $const);
        }
        if ($c->enum !== null) {
            $enum = $c->enum;
            $checks[] = static function (mixed $value, self $check) use ($enum): bool {
                foreach ($enum as $candidate) {
                    if (self::same($value, $candidate)) {
                        return true;
                    }
                }

                return false;
            };
        }

        return $checks;
    }

    /**
     * @return array<\Closure(mixed, self): bool>
     */
    private static function combinators(CompiledSchema $c): array
    {
        $checks = [];
        foreach ($c->allOf as $sub) {
            $checks[] = self::compile($sub);
        }
        if ($c->anyOf !== null) {
            $checks[] = self::branches($c->anyOf, true);
        }
        if ($c->oneOf !== null) {
            $checks[] = self::branches($c->oneOf, false);
        }
        if ($c->not !== null) {
            $not = self::compile($c->not);
            $checks[] = static fn (mixed $value, self $check): bool => !$not($value, $check);
        }
        if ($c->hasIf) {
            $if = self::compile($c->if);
            $then = self::compile($c->then);
            $else = self::compile($c->else);
            $checks[] = static fn (mixed $value, self $check): bool => $if($value, $check) ? $then($value, $check) : $else($value, $check);
        }

        return $checks;
    }

    /**
     * `SchemaValidator::count()`: a branch list that dispatches on the node type runs only the branch of that type.
     *
     * @param array<\stdClass|bool> $schemas
     * @param bool $any
     *
     * @return \Closure(mixed, self): bool
     */
    private static function branches(array $schemas, bool $any): Closure
    {
        $byType = self::dispatch($schemas);
        if ($byType !== null && $byType !== []) {
            $targets = [];
            foreach ($byType as $type => $sub) {
                $targets[$type] = self::compile(self::resolve((string)$sub->{'$ref'}));
            }

            return static function (mixed $value, self $check) use ($targets): bool {
                $type = $value instanceof Node ? $value->type
                    : ($value instanceof stdClass && isset($value->type) && is_string($value->type) ? $value->type : null);
                $target = $type === null ? null : ($targets[$type] ?? null);

                return $target !== null && $target($value, $check);
            };
        }
        $compiled = array_map(self::compile(...), $schemas);

        return static function (mixed $value, self $check) use ($compiled, $any): bool {
            $n = 0;
            foreach ($compiled as $one) {
                if ($one($value, $check)) {
                    $n++;
                    if ($any) {
                        return true;
                    }
                }
            }

            return $n === 1;
        };
    }

    /**
     * The branch of each node type when an item schema is nothing but a type-dispatched `oneOf` or `anyOf`.
     *
     * @return array<string, \Closure(mixed, self): bool>|null
     */
    private static function itemTargets(CompiledSchema $c): ?array
    {
        $only = $c->ref === null && $c->type === null && !$c->hasConst && $c->enum === null && $c->allOf === []
            && $c->not === null && !$c->hasIf && !$c->objectRules && !$c->arrayRules && $c->minLength === null
            && $c->pattern === null && $c->minimum === null && $c->maximum === null && $c->exclusiveMinimum === null;
        $list = $c->anyOf === null ? $c->oneOf : ($c->oneOf === null ? $c->anyOf : null);
        if (!$only || $list === null) {
            return null;
        }
        $byType = self::dispatch($list);
        if ($byType === null || $byType === []) {
            return null;
        }
        $targets = [];
        foreach ($byType as $type => $sub) {
            $targets[$type] = self::compile(self::resolve((string)$sub->{'$ref'}));
        }

        return $targets;
    }

    /**
     * `SchemaValidator::dispatch()`.
     *
     * @param array<\stdClass|bool> $schemas
     *
     * @return array<string, \stdClass>|null
     */
    private static function dispatch(array $schemas): ?array
    {
        $byType = [];
        foreach ($schemas as $sub) {
            $target = $sub instanceof stdClass && array_keys(get_object_vars($sub)) === ['$ref']
                ? self::resolve((string)$sub->{'$ref'}) : null;
            $const = $target instanceof stdClass && ($target->type ?? null) === 'object'
                && in_array('type', (array)($target->required ?? []), true) ? ($target->properties->type->const ?? null) : null;
            if (!is_string($const) || isset($byType[$const])) {
                return null;
            }
            $byType[$const] = $sub;
        }

        return $byType;
    }

    /**
     * @return \Closure(string): bool|null
     */
    private static function stringRules(CompiledSchema $c): ?Closure
    {
        if ($c->minLength === null && $c->pattern === null) {
            return null;
        }
        $minLength = $c->minLength;
        $regex = $c->pattern === null ? null : $c->regex;

        return static fn (string $value): bool => ($minLength === null || mb_strlen($value) >= $minLength)
            && ($regex === null || preg_match($regex, $value));
    }

    /**
     * @return \Closure(int): bool|null
     */
    private static function numberRules(CompiledSchema $c): ?Closure
    {
        if ($c->minimum === null && $c->maximum === null && $c->exclusiveMinimum === null) {
            return null;
        }
        $minimum = $c->minimum;
        $maximum = $c->maximum;
        $exclusive = $c->exclusiveMinimum;

        return static fn (int $value): bool => ($minimum === null || $value >= $minimum)
            && ($maximum === null || $value <= $maximum)
            && ($exclusive === null || $value > $exclusive);
    }

    /**
     * The members of an object value, or null for any other value.
     *
     * @return array<mixed>|null
     */
    private function propsOf(mixed $value): ?array
    {
        if ($value instanceof Node) {
            return $this->fieldsOf($value);
        }

        return $value instanceof stdClass ? get_object_vars($value) : null;
    }

    /**
     * `SchemaValidator::objectRules()` and `member()`; `$typed` folds in the `object` type check.
     *
     * @return ($typed is true ? \Closure(mixed, self): bool : \Closure(\MarkupCarve\Carve\Node|\stdClass, self): bool)
     */
    private static function objectRules(CompiledSchema $c, bool $typed = false): Closure
    {
        $properties = [];
        foreach ($c->propertyChecks as $key => $sub) {
            $properties[$key] = is_bool($sub) ? static fn (mixed $value, self $check): bool => $sub : self::build($sub);
        }
        $additional = $c->additional === null ? null : self::compile($c->additional);
        if ($c->propertyNames === null && $c->patternProperties === [] && $c->dependentRequired === [] && $c->maxProperties === null) {
            return self::plainObject($c, $properties, $additional, $typed);
        }
        $full = self::fullObject($c, $properties, $additional);

        return $typed ? static fn (mixed $value, self $check): bool => ($value instanceof Node || $value instanceof stdClass)
            && $full($value, $check) : $full;
    }

    /**
     * Object rules with `required`, `minProperties`, `properties` and `additionalProperties` only. A one-keyword
     * property schema is checked in place.
     *
     * @param \MarkupCarve\Carve\Json\CompiledSchema $c
     * @param array<string, \Closure(mixed, self): bool> $properties
     * @param (\Closure(mixed, self): bool)|null $additional
     * @param bool $typed
     *
     * @return \Closure(mixed, self): bool
     */
    private static function plainObject(CompiledSchema $c, array $properties, ?Closure $additional, bool $typed): Closure
    {
        $required = $c->required;
        $minProperties = $c->minProperties;
        $simple = [];
        foreach ($c->propertyChecks as $key => $sub) {
            $one = $sub instanceof CompiledSchema ? self::inPlace($sub) : null;
            if ($one !== null) {
                $simple[$key] = $one;
            }
        }

        return static function (
            mixed $value,
            self $check,
        ) use (
            $required,
            $minProperties,
            $properties,
            $simple,
            $additional,
            $typed,
        ): bool {
            $props = $check->propsOf($value);
            if ($props === null) {
                return !$typed;
            }
            foreach ($required as $key) {
                if (!array_key_exists($key, $props)) {
                    return false;
                }
            }
            if ($minProperties !== null && count($props) < $minProperties) {
                return false;
            }
            foreach ($props as $key => $item) {
                $key = (string)$key;
                $one = $simple[$key] ?? null;
                if ($one !== null) {
                    if (!self::inPlaceOk($one, $item)) {
                        return false;
                    }

                    continue;
                }
                $sub = $properties[$key] ?? null;
                if ($sub !== null ? !$sub($item, $check) : $additional !== null && !$additional($item, $check)) {
                    return false;
                }
            }

            return true;
        };
    }

    /**
     * `[1, const]` for a scalar `const` schema, `[2, type]` for a string, boolean or array `type` schema.
     *
     * @return array{int, mixed}|null
     */
    private static function inPlace(CompiledSchema $sub): ?array
    {
        $const = $sub->const;
        if ($sub->kind === CompiledSchema::CONST_ONLY && (is_string($const) || is_int($const) || is_bool($const) || $const === null)) {
            return [1, $const];
        }
        if ($sub->kind === CompiledSchema::TYPE_ONLY && in_array($sub->type, ['string', 'boolean', 'array'], true)) {
            return [2, $sub->type];
        }

        return null;
    }

    /**
     * @param array{int, mixed} $one
     * @param mixed $item
     *
     * @return bool
     */
    private static function inPlaceOk(array $one, mixed $item): bool
    {
        if ($one[0] === 1) {
            return self::same($item, $one[1]);
        }

        return match ($one[1]) {
            'string' => is_string($item),
            'boolean' => is_bool($item),
            default => is_array($item),
        };
    }

    /**
     * @param \MarkupCarve\Carve\Json\CompiledSchema $c
     * @param array<string, \Closure(mixed, self): bool> $properties
     * @param (\Closure(mixed, self): bool)|null $additional
     *
     * @return \Closure(\MarkupCarve\Carve\Node|\stdClass, self): bool
     */
    private static function fullObject(CompiledSchema $c, array $properties, ?Closure $additional): Closure
    {
        $required = $c->required;
        $minProperties = $c->minProperties;
        $maxProperties = $c->maxProperties;
        $dependent = $c->dependentRequired;
        $names = $c->propertyNames === null ? null : self::compile($c->propertyNames);
        $patterns = [];
        foreach ($c->patternProperties as [$regex, $sub]) {
            $patterns[] = [$regex, self::compile($sub)];
        }

        return static function (
            Node|stdClass $value,
            self $check,
        ) use (
            $required,
            $minProperties,
            $maxProperties,
            $dependent,
            $names,
            $properties,
            $patterns,
            $additional,
        ): bool {
            $props = $check->objectFields($value);
            $n = count($props);
            if (($minProperties !== null && $n < $minProperties) || ($maxProperties !== null && $n > $maxProperties)) {
                return false;
            }
            foreach ($required as $key) {
                if (!array_key_exists($key, $props)) {
                    return false;
                }
            }
            foreach ($dependent as $key => $needs) {
                foreach (array_key_exists($key, $props) ? $needs : [] as $need) {
                    if (!array_key_exists($need, $props)) {
                        return false;
                    }
                }
            }
            foreach ($props as $key => $item) {
                if (!self::member((string)$key, $item, $check, $names, $properties, $patterns, $additional)) {
                    return false;
                }
            }

            return true;
        };
    }

    /**
     * `SchemaValidator::member()`.
     *
     * @param string $key
     * @param mixed $item
     * @param self $check
     * @param (\Closure(mixed, self): bool)|null $names
     * @param array<string, \Closure(mixed, self): bool> $properties
     * @param array<array{string, \Closure(mixed, self): bool}> $patterns
     * @param (\Closure(mixed, self): bool)|null $additional
     *
     * @return bool
     */
    private static function member(
        string $key,
        mixed $item,
        self $check,
        ?Closure $names,
        array $properties,
        array $patterns,
        ?Closure $additional,
    ): bool {
        if ($names !== null && !$names($key, $check)) {
            return false;
        }
        $seen = false;
        $sub = $properties[$key] ?? null;
        if ($sub !== null) {
            $seen = true;
            if (!$sub($item, $check)) {
                return false;
            }
        }
        foreach ($patterns as [$regex, $pattern]) {
            if (preg_match($regex, $key)) {
                $seen = true;
                if (!$pattern($item, $check)) {
                    return false;
                }
            }
        }

        return $seen || $additional === null || $additional($item, $check);
    }

    /**
     * `SchemaValidator::arrayRules()`.
     *
     * @return \Closure(array<mixed>, self): bool
     */
    private static function arrayRules(CompiledSchema $c): Closure
    {
        $minItems = $c->minItems;
        $maxItems = $c->maxItems;
        $prefix = [];
        foreach ($c->prefixChecks as $i => $sub) {
            $prefix[$i] = is_bool($sub) ? static fn (mixed $value, self $check): bool => $sub : self::build($sub);
        }
        $items = $c->itemsCheck;
        $targets = $items instanceof CompiledSchema ? self::itemTargets($items) : null;
        if ($targets !== null && $prefix === [] && !$c->uniqueItems) {
            return self::dispatchedItems($minItems, $maxItems, $targets);
        }
        $itemsCheck = is_bool($items) ? static fn (mixed $value, self $check): bool => $items : self::build($items);
        $unique = $c->uniqueItems;

        return static function (array $value, self $check) use ($minItems, $maxItems, $prefix, $itemsCheck, $unique): bool {
            $n = count($value);
            if (($minItems !== null && $n < $minItems) || ($maxItems !== null && $n > $maxItems)) {
                return false;
            }
            foreach ($value as $i => $item) {
                if (!($prefix[$i] ?? $itemsCheck)($item, $check)) {
                    return false;
                }
            }

            return !$unique || self::uniqueScalars($value);
        };
    }

    /**
     * Items whose schema is a `oneOf` or `anyOf` dispatched on the node type.
     *
     * @param float|int|null $minItems
     * @param float|int|null $maxItems
     * @param array<string, \Closure(mixed, self): bool> $targets
     *
     * @return \Closure(array<mixed>, self): bool
     */
    private static function dispatchedItems(float|int|null $minItems, float|int|null $maxItems, array $targets): Closure
    {
        return static function (array $value, self $check) use ($minItems, $maxItems, $targets): bool {
            $n = count($value);
            if (($minItems !== null && $n < $minItems) || ($maxItems !== null && $n > $maxItems)) {
                return false;
            }
            foreach ($value as $item) {
                $type = $item instanceof Node ? $item->type
                    : ($item instanceof stdClass && isset($item->type) && is_string($item->type) ? $item->type : null);
                $target = $type === null ? null : ($targets[$type] ?? null);
                if ($target === null) {
                    return false;
                }
                $template = $item instanceof Node && $check->templates !== [] ? spl_object_id($item) : null;
                if ($template !== null && isset($check->templates[$template])) {
                    if (!isset($check->templates[$template][spl_object_id($target)])) {
                        if (!$target($item, $check)) {
                            return false;
                        }
                        $check->templates[$template][spl_object_id($target)] = true;
                    }

                    continue;
                }
                if (!$target($item, $check)) {
                    return false;
                }
            }

            return true;
        };
    }

    /**
     * `uniqueItems` as `SchemaValidator` compares them, for a list of scalars.
     *
     * @param array<mixed> $value
     *
     * @throws \MarkupCarve\Carve\Json\Unmirrored
     *
     * @return bool
     */
    private static function uniqueScalars(array $value): bool
    {
        foreach ($value as $item) {
            if (!is_string($item) && !is_int($item) && !is_bool($item) && $item !== null) {
                throw new Unmirrored();
            }
        }

        return count(array_unique(array_map('serialize', $value))) === count($value);
    }

    /**
     * `SchemaValidator::same()` for the values a mirrored tree holds.
     *
     * @throws \MarkupCarve\Carve\Json\Unmirrored
     */
    private static function same(mixed $value, mixed $const): bool
    {
        if (
            (is_string($value) || is_int($value) || is_bool($value) || $value === null)
            && (is_string($const) || is_int($const) || is_bool($const) || $const === null)
        ) {
            return $value === $const;
        }

        throw new Unmirrored();
    }

    /**
     * @return \Closure(mixed, self): bool
     */
    private static function typeCheck(mixed $type): Closure
    {
        return match ($type) {
            'object' => static fn (mixed $value, self $check): bool => $value instanceof Node || $value instanceof stdClass,
            'array' => static fn (mixed $value, self $check): bool => is_array($value),
            'string' => static fn (mixed $value, self $check): bool => is_string($value),
            'integer', 'number' => static fn (mixed $value, self $check): bool => is_int($value),
            'boolean' => static fn (mixed $value, self $check): bool => is_bool($value),
            default => static fn (mixed $value, self $check): bool => self::typeOk($value, $type),
        };
    }

    private static function typeOk(mixed $value, mixed $type): bool
    {
        foreach ((array)$type as $t) {
            $ok = match ($t) {
                'object' => $value instanceof Node || $value instanceof stdClass,
                'array' => is_array($value),
                'string' => is_string($value),
                'integer', 'number' => is_int($value),
                'boolean' => is_bool($value),
                'null' => $value === null,
                default => false,
            };
            if ($ok) {
                return true;
            }
        }

        return false;
    }

    /**
     * `SchemaValidator::resolve()` against the AST schema.
     */
    private static function resolve(string $ref): stdClass|bool
    {
        if (isset(self::$refs[$ref])) {
            return self::$refs[$ref];
        }
        $node = self::$root ??= TreeReader::schema();
        foreach (explode('/', substr($ref, 2)) as $part) {
            $node = $node->{str_replace(['~1', '~0'], ['/', '~'], $part)};
        }

        return self::$refs[$ref] = $node;
    }
}
