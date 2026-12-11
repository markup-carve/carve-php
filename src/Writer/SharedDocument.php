<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Document;
use ReflectionClass;
use UnitEnum;

/**
 * The parsed document `format()` writes from where its source repeats itself: without node positions, which the writer
 * does not read there, and with equal subtrees shared as one object, as `SharedTree` shares the array form.
 *
 * Generated AST classes take public properties as constructor arguments, except fixed discriminators.
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 *
 * @internal
 */
final class SharedDocument
{
    /**
     * @var string
     */
    private const AST_NAMESPACE = 'MarkupCarve\\Carve\\Ast\\';

    /**
     * @var int The bytes of a long line `pays()` compares at a time.
     */
    private const PIECE = 256;

    /**
     * @var array<string, object> Shared objects by content key.
     */
    private array $seen = [];

    /**
     * @var array<int, string> Content keys by object id, for objects this walk returned.
     */
    private array $keys = [];

    /**
     * Whether each class accepts kind as a constructor argument.
     *
     * @var array<class-string, bool>
     */
    private array $kindConstructorFields = [];

    /**
     * Whether a source repeats enough of itself for shared subtrees to save memory: over three quarters of its bytes
     * stand in pieces an earlier piece spells the same. A piece is a line, or `PIECE` bytes of a longer line from its
     * start, so a long line repeated with another ending still counts. Below that the copy costs more than it saves.
     */
    public function pays(string $source): bool
    {
        $seen = [];
        $repeated = 0;
        foreach (explode("\n", $source) as $line) {
            $length = strlen($line);
            for ($at = 0; $at === 0 || $at < $length; $at += self::PIECE) {
                $piece = substr($line, $at, self::PIECE);
                if (isset($seen[$piece])) {
                    $repeated += strlen($piece);
                } else {
                    $seen[$piece] = true;
                }
            }
        }

        return $repeated * 4 > strlen($source) * 3;
    }

    public function document(Document $document): Document
    {
        $shared = $this->share($document);
        assert($shared instanceof Document);

        return $shared;
    }

    /**
     * The shared copy of an AST object.
     */
    private function share(object $object): object
    {
        $fields = [];
        $key = $object::class;
        $node = $object instanceof Node;
        foreach ((array)$object as $name => $value) {
            // A null field adds nothing to the key: the class fixes the fields, and each set one names itself.
            if ($value === null || ($node && $name === 'pos')) {
                $fields[$name] = null;

                continue;
            }
            if (is_string($value)) {
                $fields[$name] = $value;
                $key .= "\1" . $name . "\1" . strlen($value) . ':' . $value;

                continue;
            }
            assert(is_array($value) || is_object($value) || is_scalar($value));
            [$fields[$name], $part] = $this->value($value);
            $key .= "\2" . $name . "\2" . $part;
        }
        $key = hash('xxh128', $key, true);
        if (!isset($this->seen[$key])) {
            $class = $object::class;
            if (array_key_exists('kind', $fields) && !$this->acceptsKind($class)) {
                unset($fields['kind']);
            }
            $shared = new $class(...$fields);
            $this->seen[$key] = $shared;
            $this->keys[spl_object_id($shared)] = $key;
        }

        return $this->seen[$key];
    }

    /**
     * Whether this generated class takes kind in its constructor.
     *
     * @param class-string $class
     */
    private function acceptsKind(string $class): bool
    {
        if (array_key_exists($class, $this->kindConstructorFields)) {
            return $this->kindConstructorFields[$class];
        }
        $constructor = (new ReflectionClass($class))->getConstructor();
        foreach ($constructor?->getParameters() ?? [] as $parameter) {
            if ($parameter->getName() === 'kind') {
                return $this->kindConstructorFields[$class] = true;
            }
        }

        return $this->kindConstructorFields[$class] = false;
    }

    /**
     * A field value without positions, and its content key.
     *
     * @param object|array<array-key, DecodedValue>|float|int|bool $value
     *
     * @return array{array<array-key, DecodedValue>|object|string|int|float|bool|null, string}
     */
    private function value(object|array|float|int|bool $value): array
    {
        if (is_array($value)) {
            $out = [];
            $key = 'a' . count($value);
            foreach ($value as $at => $item) {
                if ($item instanceof Node) {
                    $out[$at] = $this->share($item);
                    $key .= "\3" . $at . "\4" . $this->keys[spl_object_id($out[$at])];

                    continue;
                }
                if (is_array($item) || is_object($item) || is_int($item) || is_float($item) || is_bool($item)) {
                    [$out[$at], $part] = $this->value($item);
                } else {
                    $out[$at] = $item;
                    $part = is_string($item) ? 's' . strlen($item) . ':' . $item : 'N';
                }
                $key .= "\3" . $at . "\4" . $part;
            }

            return [$out, $key . "\5"];
        }
        if ($value instanceof UnitEnum) {
            return [$value, 'e' . $value::class . '::' . $value->name];
        }
        if (is_bool($value)) {
            return [$value, $value ? 'b1' : 'b0'];
        }
        if (is_int($value)) {
            return [$value, 'i' . $value];
        }
        if (!is_object($value)) {
            return [$value, serialize($value)];
        }
        if (!str_starts_with($value::class, self::AST_NAMESPACE)) {
            return [$value, 'x' . spl_object_id($value)];
        }
        $shared = $this->share($value);

        return [$shared, 'o' . $this->keys[spl_object_id($shared)]];
    }
}
