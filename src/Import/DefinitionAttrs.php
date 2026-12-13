<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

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
     * The classes, a class given twice written once (C2-H-141 with the class rule of C2-H-009).
     *
     * @return array<string>
     */
    public function uniqueClasses(): array
    {
        return array_values(array_unique($this->classes));
    }

    /**
     * An authored `lang` key of the definition that the rendered element still holds as its HTML language.
     */
    public function heldLanguageKey(?string $lang): bool
    {
        if ($lang === null || $this->lang !== null) {
            return false;
        }
        foreach ($this->keyValues as [$name, $value]) {
            if (strtolower($name) === 'lang' && $value === $lang) {
                return true;
            }
        }

        return false;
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
        $keyValues = [];
        foreach ($this->keyValues as $pair) {
            if (isset($names[strtolower($pair[0])])) {
                $keyValues[] = $pair;
            }
        }
        if (count($keyValues) === count($this->keyValues)) {
            return $this;
        }

        return new self($this->value, $this->id, $this->classes, $keyValues, $this->lang);
    }

    /**
     * The `attrs` field of a tree node with these attributes, or null when there are none.
     *
     * @return array{id?: string, classes?: array<string>, keyValues?: array<array{0: string, 1: string}>}|null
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
