<?php

declare(strict_types=1);

namespace MarkupCarve\Carve;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Inline\InlineBuilder;
use function count;
use function in_array;

/**
 * The `attrs` value of a node (C2-A-032) plus the language part, which becomes the node's `lang`
 * field (C2-A-037).
 *
 * @internal
 */
final class Attrs
{
    /**
     * @var list<string>
     */
    private const SEMANTIC_KEYS = ['abbr', 'time', 'kbd'];

    public ?string $id = null;

    /**
     * @var array{0: int, 1: int}|null
     */
    public ?array $idRange = null;

    /**
     * @var array<string>
     */
    public array $classes = [];

    /**
     * Key-value pairs in written order; the map from lowered key to index merges later values in place.
     *
     * @var array<array{0: string, 1: string}>
     */
    public array $pairs = [];

    /**
     * Positions during key insertion. Decoders can supply pairs directly and renderers rewrite cloned lists.
     *
     * @var array<string, int>
     */
    private array $keyPositions = [];

    public ?string $lang = null;

    /**
     * The value written last to `abbr`, `time` or `kbd` in any spelling, which a non-span node keeps (C2-A-035).
     *
     * @var array<string, string>
     */
    private array $semanticLast = [];

    public function __clone(): void
    {
        $this->keyPositions = [];
    }

    /**
     * @return bool
     */
    public function isEmpty(): bool
    {
        return $this->id === null && $this->classes === [] && $this->pairs === [] && $this->lang === null;
    }

    /**
     * C2-A-035, C2-I-039: classes add up, a later id, language or key replaces an earlier one; key names
     * compare without ASCII case and keep the first spelling and place.
     *
     * @param \MarkupCarve\Carve\Attrs $other
     *
     * @return void
     */
    public function merge(Attrs $other): void
    {
        if ($other->id !== null) {
            $this->id = $other->id;
            $this->idRange = $other->idRange;
        }
        foreach ($other->classes as $class) {
            $this->classes[] = $class;
        }
        if ($other->lang !== null) {
            $this->lang = $other->lang;
        }
        foreach ($other->pairs as [$key, $value]) {
            $this->setKey($key, $value);
        }
        $this->semanticLast = $other->semanticLast + $this->semanticLast;
    }

    /**
     * @param string $key
     * @param string $value
     *
     * @return void
     */
    public function setKey(string $key, string $value): void
    {
        $lower = strtolower($key);
        if (in_array($lower, self::SEMANTIC_KEYS, true)) {
            $this->semanticLast[$lower] = $value;
        }
        if (count($this->keyPositions) !== count($this->pairs)) {
            $this->keyPositions = [];
            foreach ($this->pairs as $i => [$name]) {
                $this->keyPositions[$this->positionKey($name)] ??= $i;
            }
        }
        $slot = $this->positionKey($key);
        if (isset($this->keyPositions[$slot])) {
            $this->pairs[$this->keyPositions[$slot]][1] = $value;

            return;
        }
        $this->keyPositions[$slot] = count($this->pairs);
        $this->pairs[] = [$key, $value];
    }

    /**
     * C2-A-035: reserve uppercase index entries for the exact lowercase semantic keys.
     * All ordinary spellings, including ABBR, Time and Kbd, use lowercase entries.
     */
    private function positionKey(string $key): string
    {
        return in_array($key, self::SEMANTIC_KEYS, true) ? strtoupper($key) : strtolower($key);
    }

    /**
     * @param string $key
     *
     * @return string|null
     */
    public function get(string $key): ?string
    {
        $lower = strtolower($key);
        foreach ($this->pairs as [$k, $v]) {
            if (strtolower($k) === $lower) {
                return $v;
            }
        }

        return null;
    }

    /**
     * A key a construct consumes, matched in the letter case written (C2-B-227, carve-php#5788).
     *
     * @param string $key
     *
     * @return string|null
     */
    public function exact(string $key): ?string
    {
        foreach ($this->pairs as [$k, $v]) {
            if ($k === $key) {
                return $v;
            }
        }

        return null;
    }

    /**
     * Removes a key matched in the letter case written.
     *
     * @param string $key
     *
     * @return void
     */
    public function removeExact(string $key): void
    {
        foreach ($this->pairs as $i => [$k]) {
            if ($k === $key) {
                unset($this->pairs[$i]);
                $this->pairs = array_values($this->pairs);
                $this->keyPositions = [];

                return;
            }
        }
    }

    /**
     * @param string $key
     *
     * @return void
     */
    public function remove(string $key): void
    {
        $lower = strtolower($key);
        foreach ($this->pairs as $i => [$k]) {
            if (strtolower($k) === $lower) {
                unset($this->pairs[$i]);
                $this->pairs = array_values($this->pairs);
                $this->keyPositions = [];

                return;
            }
        }
    }

    /**
     * @param \MarkupCarve\Carve\Node $node
     *
     * @return void
     */
    public function applyTo(Node $node): void
    {
        if ($this->lang !== null) {
            $node->f['lang'] = $this->lang;
        }
        if ($this->id === null && $this->classes === [] && $this->pairs === []) {
            return;
        }
        $existing = $node->attrs();
        if ($existing instanceof self) {
            $existing->merge($this);
            if ($node->kind !== NodeType::Span) {
                $existing->mergeSemanticVariants();
            }

            return;
        }
        $copy = clone $this;
        $copy->lang = null;
        if ($node->kind !== NodeType::Span) {
            $copy->mergeSemanticVariants();
        }
        $node->f['attrs'] = $copy;
    }

    /**
     * `applyTo()` for a scanned inline builder; the language stays on the node.
     *
     * @internal
     */
    public function applyToBuilder(InlineBuilder $node): void
    {
        if ($this->lang !== null) {
            if ($node->lang === null && $node->attrs !== null) {
                $node->langFirst = false;
            }
            $node->lang = $this->lang;
        }
        if ($this->id === null && $this->classes === [] && $this->pairs === []) {
            return;
        }
        $existing = $node->attrs;
        if ($existing !== null) {
            $existing->merge($this);
            if ($node->kind !== NodeType::Span) {
                $existing->mergeSemanticVariants();
            }

            return;
        }
        $copy = clone $this;
        $copy->lang = null;
        if ($node->kind !== NodeType::Span) {
            $copy->mergeSemanticVariants();
        }
        $node->attrs = $copy;
    }

    /**
     * Finish an attribute builder for a readonly AST node. The language stays on the node itself.
     * The block or inline builder owns this instance after its subtree closes.
     *
     * @internal
     */
    public function finishTyped(bool $span = false): ?Attributes
    {
        if (!$span) {
            $this->mergeSemanticVariants();
        }
        $this->id = $this->id === null ? null : Utf8::repairIfNeeded($this->id);
        $this->lang = $this->lang === null ? null : Utf8::repairIfNeeded($this->lang);
        $this->classes = array_map(Utf8::repairIfNeeded(...), $this->classes);
        $this->keyPositions = [];
        foreach ($this->pairs as $index => [$key, $value]) {
            $this->pairs[$index] = [Utf8::repairIfNeeded($key), Utf8::repairIfNeeded($value)];
        }
        if ($this->id === null && $this->classes === [] && $this->pairs === []) {
            return null;
        }

        return new Attributes(
            id: $this->id,
            classes: $this->classes === [] ? null : array_values($this->classes),
            keyValues: $this->pairs === [] ? null : array_values($this->pairs),
        );
    }

    private function mergeSemanticVariants(): void
    {
        $pairs = [];
        $seen = [];
        foreach ($this->pairs as [$name, $value]) {
            $lower = strtolower($name);
            if (isset($seen[$lower])) {
                $index = $seen[$lower];
                $pairs[$index] = [$pairs[$index][0], $this->semanticLast[$lower] ?? $value];
            } else {
                $seen[$lower] = count($pairs);
                $pairs[] = [$name, $value];
            }
        }
        $this->pairs = $pairs;
        $this->keyPositions = [];
    }
}
