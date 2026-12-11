<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use UnitEnum;
use WeakMap;

/**
 * Memo keys of AST nodes: the content of a subtree without node positions, which the writer does not read on the tree
 * it writes, so a subtree spelled the same at another place takes the same key. Nodes are readonly, so each key is
 * kept for as long as its node lives.
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 *
 * @internal
 */
final class NodeKeys
{
    /**
     * @var string
     */
    private const AST_NAMESPACE = 'MarkupCarve\\Carve\\Ast\\';

    /**
     * The marker of a key in `inputs()`, which no decoded value holds.
     *
     * @var string
     */
    private const KEYED = "\0node";

    /**
     * @var \WeakMap<object, string>
     */
    private WeakMap $keys;

    public function __construct()
    {
        $this->keys = new WeakMap();
    }

    /**
     * The binary key of an AST object and everything inside it.
     */
    public function of(object $object): string
    {
        return $this->keys[$object] ??= $this->key($object);
    }

    /**
     * What a write reads, with each node in it replaced by its key, for a memo that serializes it.
     *
     * @param array<array-key, DecodedValue> $inputs
     *
     * @return array<array-key, DecodedValue>
     */
    public function inputs(array $inputs): array
    {
        $out = [];
        foreach ($inputs as $at => $item) {
            $out[$at] = $item instanceof Node ? [self::KEYED, $this->of($item)] : (is_array($item) ? $this->inputs($item) : $item);
        }

        return $out;
    }

    private function key(object $object): string
    {
        $key = $object::class;
        $node = $object instanceof Node;
        foreach ((array)$object as $name => $value) {
            // A null field adds nothing to the key: the class fixes the fields, and each set one names itself.
            if ($value === null || ($node && $name === 'pos')) {
                continue;
            }
            if (is_string($value)) {
                $key .= "\1" . $name . "\1" . strlen($value) . ':' . $value;

                continue;
            }
            assert(is_array($value) || is_object($value) || is_scalar($value));
            $key .= "\2" . $name . "\2" . $this->part($value);
        }

        return hash('xxh128', $key, true);
    }

    /**
     * @param object|array<array-key, DecodedValue>|float|int|bool $value
     */
    private function part(object|array|float|int|bool $value): string
    {
        if (is_array($value)) {
            $key = 'a' . count($value);
            foreach ($value as $at => $item) {
                $part = is_array($item) || is_object($item) || is_int($item) || is_float($item) || is_bool($item)
                    ? $this->part($item) : (is_string($item) ? 's' . strlen($item) . ':' . $item : 'N');
                $key .= "\3" . $at . "\4" . $part;
            }

            return $key . "\5";
        }
        if ($value instanceof UnitEnum) {
            return 'e' . $value::class . '::' . $value->name;
        }
        if (is_bool($value)) {
            return $value ? 'b1' : 'b0';
        }
        if (is_int($value)) {
            return 'i' . $value;
        }
        if (!is_object($value)) {
            return serialize($value);
        }
        if (!str_starts_with($value::class, self::AST_NAMESPACE)) {
            return 'x' . spl_object_id($value);
        }

        return 'o' . $this->of($value);
    }
}
