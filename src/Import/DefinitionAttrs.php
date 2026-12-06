<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

use MarkupCarve\Carve\AttributeParser;
use MarkupCarve\Carve\Attrs as BlockAttrs;

/**
 * C2-H-224: the attributes and the language of a definition, with the `data-carve-ref-attrs` value that spelled them.
 *
 * @internal
 */
final class DefinitionAttrs
{
    /**
     * @param string $value
     * @param string|null $id
     * @param array<string> $classes
     * @param array<array{0: string, 1: string}> $keyValues
     * @param string|null $lang
     */
    public function __construct(
        public readonly string $value,
        public readonly ?string $id,
        public readonly array $classes,
        public readonly array $keyValues,
        public readonly ?string $lang,
    ) {
    }

    /**
     * C2-I-028: the value read as one whole attribute block with at least one part, or null.
     */
    public static function read(string $value): ?self
    {
        $parts = new BlockAttrs();
        if (!str_starts_with($value, '{') || AttributeParser::read($value, 0, strlen($value), $parts) !== strlen($value)) {
            return null;
        }
        if (AttributeParser::$lastEmpty) {
            return null;
        }

        return new self($value, $parts->id, $parts->classes, $parts->pairs, $parts->lang);
    }

    /**
     * The classes, a class given twice written once (C2-H-141 with the class rule of C2-H-009).
     *
     * @return array<string>
     */
    public function uniqueClasses(): array
    {
        return array_values(array_unique($this->classes));
    }

    /**
     * C2-H-225: without the keys the element does not hold, as the render drops them (C2-H-116, C2-H-161).
     *
     * @param array<array{0: string, 1: string}> $held
     */
    public function withHeldKeys(array $held): self
    {
        $names = [];
        foreach ($held as [$name]) {
            $names[strtolower($name)] = true;
        }
        $keyValues = array_values(array_filter($this->keyValues, static fn (array $pair): bool => isset($names[strtolower($pair[0])])));
        if (count($keyValues) === count($this->keyValues)) {
            return $this;
        }

        return new self($this->value, $this->id, $this->classes, $keyValues, $this->lang);
    }

    /**
     * The `attrs` field of a tree node with these attributes, or null when there are none.
     *
     * @return array<string, mixed>|null
     */
    public function treeAttrs(): ?array
    {
        $attrs = [];
        if ($this->id !== null) {
            $attrs['id'] = $this->id;
        }
        if ($this->classes !== []) {
            $attrs['classes'] = $this->classes;
        }
        if ($this->keyValues !== []) {
            $attrs['keyValues'] = $this->keyValues;
        }

        return $attrs === [] ? null : $attrs;
    }
}
