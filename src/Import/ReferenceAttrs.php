<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

use MarkupCarve\Carve\AttributeParser;
use MarkupCarve\Carve\Attrs as BlockAttrs;
use MarkupCarve\Carve\Merge\JsonValue;
use UnexpectedValueException;

/**
 * C2-H-224, C2-H-225: the attributes a link definition merged into a reference, which a render with `roundtrip` names in
 * `data-carve-ref-attrs` so the import can give them back to the definition.
 *
 * Tree nodes are arrays that get copied, so a node that left definition attributes out of its own carries the index of
 * that record in a temporary field; `restoreUnheld` removes the field before the tree is read.
 *
 * @phpstan-import-type Json from \MarkupCarve\Carve\Merge\JsonValue
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 * @internal
 */
final class ReferenceAttrs
{
    /**
     * @var string
     */
    public const CARRIER = 'data-carve-ref-attrs';

    /**
     * @var string
     */
    private const FIELD = '_definitionAttrs';

    /**
     * The definition attributes the first element of each key named, or false where it named none.
     *
     * @var array<string, \MarkupCarve\Carve\Import\DefinitionAttrs|false>
     */
    private array $first = [];

    /**
     * The key and the definition attributes each recorded reference left out of its own.
     *
     * @var array<int, array{0: string, 1: \MarkupCarve\Carve\Import\DefinitionAttrs}>
     */
    private array $given = [];

    public function __construct(private ImportContext $context)
    {
    }

    /**
     * C2-H-186, C2-H-225: the attributes of the element of a reference, or of one that is none, without those its
     * definition gave it; the second value records what the definition gave, for `tag`.
     *
     * @param \MarkupCarve\Carve\Import\HtmlNode $node
     * @param string|null $key
     * @param array<string> $omit The structural names `Attrs::of` leaves out.
     *
     * @return array{0: array<string, Json>, 1: int|null} The fields `attrs`, `lang` and `dir`, and the record.
     */
    public function split(HtmlNode $node, ?string $key, array $omit): array
    {
        $mapped = [];
        $json = new JsonValue();
        foreach (Attrs::of($node, $this->context, $omit) as $name => $field) {
            if ($json->isJson($field)) {
                $mapped[$name] = $field;
            }
        }
        if ($key === null) {
            $this->reportStray($node);

            return [$mapped, null];
        }
        $read = $this->named($node, $key, $mapped);
        if ($read === null) {
            return [$mapped, null];
        }
        // Only what the rebuilt definition keeps leaves the element: the first element of the key decides it.
        $first = $this->first[$key] ?? false;
        $id = count($this->given);
        $this->given[$id] = [$key, $read];

        return [$this->ownAttrs($mapped, $first === false ? $read : $first), $id];
    }

    /**
     * C2-H-186: the carrier on a link or image that is no reference (an autolink, a cross-reference) has no key to name.
     */
    public function reportStray(HtmlNode $node): void
    {
        if ($node->attr(self::CARRIER) !== null) {
            $this->context->ignoredCarrier($node, self::CARRIER, 'there is no reference key');
        }
    }

    /**
     * The field that records on a node what its definition gave it, to add after its other fields.
     *
     * @param int|null $given
     *
     * @return array<string, int>
     */
    public function tag(?int $given): array
    {
        return $given === null ? [] : [self::FIELD => $given];
    }

    /**
     * C2-H-191: the fields the rebuilt definition takes, the attributes and the language its first element named.
     *
     * @param string $key
     *
     * @return array{attrs?: array{id?: string, classes?: array<string>, keyValues?: array<array{0: string, 1: string}>}, lang?: string}
     */
    public function definition(string $key): array
    {
        $read = $this->first[$key] ?? false;
        if ($read === false) {
            return [];
        }
        $fields = [];
        $attrs = $read->treeAttrs();
        if ($attrs !== null) {
            $fields['attrs'] = $attrs;
        }
        if ($read->lang !== null) {
            $fields['lang'] = $read->lang;
        }

        return $fields;
    }

    /**
     * C2-H-225: where no definition of a key is rebuilt (C2-H-198, or no element of the key has a destination), the
     * attributes its carrier named stay on each reference, as without the carrier. Removes every record field.
     *
     * @param array<array<string, DecodedValue>> $blocks
     * @param array<array<string, DecodedValue>> $definitions The rebuilt definitions.
     *
     * @throws \UnexpectedValueException
     *
     * @return array<array<string, DecodedValue>>
     */
    public function restoreUnheld(array $blocks, array $definitions): array
    {
        if ($this->given === []) {
            return $blocks;
        }
        $kept = [];
        foreach ($definitions as $definition) {
            $kept[J::str($definition, 'key')] = true;
        }
        $values = $blocks;
        $this->restore($values, $kept);
        $restored = [];
        foreach ($values as $value) {
            if (!is_array($value)) {
                throw new UnexpectedValueException('A reference form changed a block into a scalar');
            }
            $restored[] = $this->fields($value);
        }

        return $restored;
    }

    /**
     * @param array<array-key, DecodedValue> $value
     *
     * @throws \UnexpectedValueException
     *
     * @return array<string, DecodedValue>
     */
    private function fields(array $value): array
    {
        $fields = [];
        foreach ($value as $key => $field) {
            if (!is_string($key)) {
                throw new UnexpectedValueException('A reference form changed a block field key');
            }
            $fields[$key] = $field;
        }

        return $fields;
    }

    /**
     * @param array<array-key, DecodedValue> $values
     * @param array<string, true> $kept
     */
    private function restore(array &$values, array $kept): void
    {
        foreach ($values as &$value) {
            if (!is_array($value)) {
                continue;
            }
            $id = $value[self::FIELD] ?? null;
            if (is_int($id)) {
                unset($value[self::FIELD]);
                [$key, $read] = $this->given[$id];
                if (!isset($kept[$key])) {
                    $value = $this->withDefinition($this->fields($value), $read);
                }
            }
            $this->restore($value, $kept);
        }
        unset($value);
    }

    /**
     * Removes the record fields from a copy of the tree that another reader takes.
     *
     * @param array<array-key, DecodedValue> $values
     */
    public function strip(array &$values): void
    {
        foreach ($values as &$value) {
            if (is_array($value)) {
                unset($value[self::FIELD]);
                $this->strip($value);
            }
        }
        unset($value);
    }

    public function recorded(): bool
    {
        return $this->given !== [];
    }

    /**
     * C2-H-186, C2-H-225: the definition attributes `node` names for `key`, or null when it names none or the carrier is
     * ignored. The first element of each key decides what its rebuilt definition carries.
     *
     * @param \MarkupCarve\Carve\Import\HtmlNode $node
     * @param string $key
     * @param array<string, Json> $mapped
     */
    private function named(HtmlNode $node, string $key, array $mapped): ?DefinitionAttrs
    {
        $value = $node->attr(self::CARRIER);
        $accepted = null;
        if ($value !== null) {
            $read = $this->read($value);
            $reason = $this->fault($key, $read, $mapped);
            if ($reason !== null) {
                $this->context->ignoredCarrier($node, self::CARRIER, $reason);
            } elseif ($read !== null) {
                $held = J::pairs(J::attrs($mapped));
                $mappedLang = J::str($mapped, 'lang');
                if (isset($mapped['lang']) && $read->heldLanguageKey($mappedLang)) {
                    $held[] = ['lang', $mappedLang];
                }
                $accepted = $read->withHeldKeys($held);
            }
        }
        if (!array_key_exists($key, $this->first)) {
            $this->first[$key] = $accepted ?? false;
        }

        return $accepted;
    }

    /**
     * @param string $key
     * @param \MarkupCarve\Carve\Import\DefinitionAttrs|null $read
     * @param array<string, Json> $mapped
     */
    private function fault(string $key, ?DefinitionAttrs $read, array $mapped): ?string
    {
        if ($read === null) {
            return 'the value is no attribute block';
        }
        if (!$this->holdsMerge($mapped, $read)) {
            return 'the element does not hold the attributes of the definition';
        }
        $first = $this->first[$key] ?? null;
        if ($first === false || ($first !== null && $first->value !== $read->value)) {
            return 'the first element of the key gives the definition other attributes';
        }

        return null;
    }

    /**
     * C2-H-186: the element holds what the merge of C2-H-141 gives it with these definition attributes.
     *
     * @param array<string, Json> $mapped
     * @param \MarkupCarve\Carve\Import\DefinitionAttrs $read
     */
    private function holdsMerge(array $mapped, DefinitionAttrs $read): bool
    {
        $attrs = J::attrs($mapped);
        $classes = J::classes($attrs);
        foreach ($read->uniqueClasses() as $index => $name) {
            if (($classes[$index] ?? null) !== $name) {
                return false;
            }
        }
        if ($read->id !== null && !isset($attrs['id'])) {
            return false;
        }

        // C2-M-052: a `lang` that is no language tag is held as a key.
        return $read->lang === null || isset($mapped['lang'])
            || in_array('lang', array_map(static fn (array $pair): string => strtolower($pair[0]), J::pairs($attrs)), true);
    }

    /**
     * C2-H-225: the attributes the reference keeps, those the merge needs beside the definition's: the definition classes
     * leave the front, and an id, a language and each key equal to the definition's leave too.
     *
     * @param array<string, Json> $mapped
     * @param \MarkupCarve\Carve\Import\DefinitionAttrs $read
     *
     * @return array<string, Json>
     */
    private function ownAttrs(array $mapped, DefinitionAttrs $read): array
    {
        if (
            ($read->lang !== null && ($mapped['lang'] ?? null) === $read->lang)
            || $read->heldLanguageKey(J::str($mapped, 'lang'))
        ) {
            unset($mapped['lang']);
        }
        if (!isset($mapped['attrs'])) {
            return $mapped;
        }
        $element = $this->attrs($mapped);
        $own = [];
        if (isset($element['id']) && $element['id'] !== $read->id) {
            $own['id'] = $element['id'];
        }
        $classes = array_slice(J::classes($element), count($read->uniqueClasses()));
        if ($classes !== []) {
            $own['classes'] = $classes;
        }
        $keyValues = [];
        foreach (J::pairs($element) as $pair) {
            // C2-H-013: the language of the definition hides its own `lang` key.
            $hidden = $read->lang !== null && strtolower($pair[0]) === 'lang';
            if ($hidden || !$this->givesKey($read->keyValues, $pair)) {
                $keyValues[] = $pair;
            }
        }
        if ($keyValues !== []) {
            $own['keyValues'] = $keyValues;
        }
        unset($mapped['attrs']);
        if ($own !== []) {
            $mapped['attrs'] = $own;
        }

        return $mapped;
    }

    /**
     * @param array<array{0: string, 1: string}> $given
     * @param array{0: string, 1: string} $pair
     */
    private function givesKey(array $given, array $pair): bool
    {
        foreach ($given as [$key, $value]) {
            if (strtolower($key) === strtolower($pair[0]) && $value === $pair[1]) {
                return true;
            }
        }

        return false;
    }

    /**
     * C2-H-141: the attributes the element held, the definition's first; a class both give is written once (C2-H-009).
     *
     * @param array<string, DecodedValue> $node
     * @param \MarkupCarve\Carve\Import\DefinitionAttrs $read
     *
     * @return array<string, DecodedValue>
     */
    private function withDefinition(array $node, DefinitionAttrs $read): array
    {
        $own = J::attrs($node);
        $ownKeys = J::pairs($own);
        $names = [];
        foreach ($ownKeys as [$name]) {
            $names[strtolower($name)] = true;
        }
        $keyValues = [];
        foreach ($read->keyValues as $pair) {
            if (!isset($names[strtolower($pair[0])])) {
                $keyValues[] = $pair;
            }
        }
        array_push($keyValues, ...$ownKeys);
        $classes = array_values(array_unique([...$read->classes, ...J::classes($own)]));
        $id = $own['id'] ?? $read->id;
        $attrs = [];
        if ($id !== null) {
            $attrs['id'] = $id;
        }
        if ($classes !== []) {
            $attrs['classes'] = $classes;
        }
        if ($keyValues !== []) {
            $attrs['keyValues'] = $keyValues;
        }
        unset($node['attrs']);
        if ($attrs !== []) {
            $node['attrs'] = $attrs;
        }
        if (!isset($node['lang']) && $read->lang !== null) {
            $node['lang'] = $read->lang;
        }

        return $node;
    }

    /**
     * The `attrs` object of a node.
     *
     * @param array<string, Json> $node
     *
     * @return array<string, Json>
     */
    private function attrs(array $node): array
    {
        $value = $node['attrs'] ?? [];
        $attrs = [];
        foreach (is_array($value) ? $value : [] as $name => $field) {
            if (is_string($name)) {
                $attrs[$name] = $field;
            }
        }

        return $attrs;
    }

    /**
     * C2-I-028: the value read as one whole attribute block with at least one part, or null.
     */
    private function read(string $value): ?DefinitionAttrs
    {
        $parts = new BlockAttrs();
        if (!str_starts_with($value, '{') || AttributeParser::read($value, 0, strlen($value), $parts, false) !== strlen($value)) {
            return null;
        }

        return new DefinitionAttrs($value, $parts->id, $parts->classes, $parts->pairs, $parts->lang);
    }
}
