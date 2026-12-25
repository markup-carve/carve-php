<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Document;
use UnitEnum;
use WeakMap;

/**
 * Memo keys of AST nodes: the content of a subtree without node positions, which the writer does not read on the tree
 * it writes, so a subtree spelled the same at another place takes the same key.
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 *
 * @internal
 */
final class NodeKeys
{
    /**
     * The final key of a readonly document used in more than one memo lookup.
     *
     * @var \WeakMap<\MarkupCarve\Carve\Ast\Node\Document, string>
     */
    private WeakMap $documents;

    /**
     * @var \WeakMap<\MarkupCarve\Carve\Writer\ReadbackScope, string>
     */
    private WeakMap $scopes;

    /**
     * The number of each object a key names by identity. An object id would pass to a later object while a memo keeps
     * the key.
     *
     * @var \WeakMap<object, int>
     */
    private WeakMap $identities;

    private int $identified = 0;

    public function __construct()
    {
        $this->documents = new WeakMap();
        $this->scopes = new WeakMap();
        $this->identities = new WeakMap();
    }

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
     * The keys of the objects one call reached, by object id, so a shared subtree is keyed once. Kept for that call
     * alone: a write keys large trees, and a key per node kept for the whole write outgrows the memory it may use.
     *
     * @var array<int, string>
     */
    private array $keys = [];

    /**
     * The binary key of an AST object and everything inside it.
     */
    public function of(object $object): string
    {
        try {
            return $object instanceof Document ? $this->documentKey($object) : $this->cached($object);
        } finally {
            $this->keys = [];
        }
    }

    /**
     * The number of `$object`, which no other object of this write takes.
     */
    public function identity(object $object): int
    {
        return $this->identities[$object] ??= ++$this->identified;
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
        try {
            return $this->replaced($inputs);
        } finally {
            $this->keys = [];
        }
    }

    /**
     * @param array<array-key, DecodedValue> $inputs
     *
     * @return array<array-key, DecodedValue>
     */
    private function replaced(array $inputs): array
    {
        $out = [];
        foreach ($inputs as $at => $item) {
            if ($item instanceof ReadbackScope) {
                // All groups in a document share this immutable scope.
                $out[$at] = $this->scopes[$item] ??= hash('xxh128', serialize($item), true);

                continue;
            }
            $out[$at] = $item instanceof Node
                ? [self::KEYED, $item instanceof Document ? $this->documentKey($item) : $this->cached($item)]
                : (is_array($item) ? $this->replaced($item) : $item);
        }

        return $out;
    }

    private function documentKey(Document $document): string
    {
        if (isset($this->documents[$document])) {
            return $this->documents[$document];
        }

        return $this->documents[$document] = $this->cached($document);
    }

    private function cached(object $object): string
    {
        return $this->keys[spl_object_id($object)] ??= $this->key($object);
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
            return 'x' . $this->identity($value);
        }

        return 'o' . $this->cached($value);
    }
}
