<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

/**
 * C2-H-224, C2-H-225: the attributes a link definition merged into a reference, which a render with `roundtrip` names in
 * `data-carve-ref-attrs` so the import can give them back to the definition.
 *
 * Tree nodes are arrays that get copied, so a node that left definition attributes out of its own carries the index of
 * that record in a temporary field; `restoreUnheld` removes the field before the tree is read.
 *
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
     * @return array{0: array<string, mixed>, 1: int|null} The fields `attrs`, `lang` and `dir`, and the record.
     */
    public function split(HtmlNode $node, ?string $key, array $omit): array
    {
        $mapped = Attrs::of($node, $this->context, $omit);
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

        return [self::ownAttrs($mapped, $first === false ? $read : $first), $id];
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
     * Records on `node` what its definition gave it.
     *
     * @param array<string, mixed> $node
     * @param int|null $given
     *
     * @return array<string, mixed>
     */
    public static function tag(array $node, ?int $given): array
    {
        if ($given !== null) {
            $node[self::FIELD] = $given;
        }

        return $node;
    }

    /**
     * C2-H-191: the rebuilt definition takes the attributes and the language its first element named.
     *
     * @param array<string, mixed> $definition
     * @param string $key
     *
     * @return array<string, mixed>
     */
    public function definition(array $definition, string $key): array
    {
        $read = $this->first[$key] ?? false;
        if ($read === false) {
            return $definition;
        }
        $attrs = $read->treeAttrs();
        if ($attrs !== null) {
            $definition['attrs'] = $attrs;
        }
        if ($read->lang !== null) {
            $definition['lang'] = $read->lang;
        }

        return $definition;
    }

    /**
     * C2-H-225: where no definition of a key is rebuilt (C2-H-198, or no element of the key has a destination), the
     * attributes its carrier named stay on each reference, as without the carrier. Removes every record field.
     *
     * @param array<array<string, mixed>> $blocks
     * @param array<string, true> $kept The keys of the rebuilt definitions.
     *
     * @return array<array<string, mixed>>
     */
    public function restoreUnheld(array $blocks, array $kept): array
    {
        if ($this->given === []) {
            return $blocks;
        }
        $values = $blocks;
        $this->restore($values, $kept);

        return ReferenceForms::checkedBlocks($values);
    }

    /**
     * @param array<mixed> $values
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
                    $value = self::withDefinition(ReferenceForms::checkedBlocks([$value])[0], $read);
                }
            }
            $this->restore($value, $kept);
        }
        unset($value);
    }

    /**
     * Removes the record fields from a copy of the tree that another reader takes.
     *
     * @param array<mixed> $values
     */
    public static function strip(array &$values): void
    {
        foreach ($values as &$value) {
            if (is_array($value)) {
                unset($value[self::FIELD]);
                self::strip($value);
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
     * @param array<string, mixed> $mapped
     */
    private function named(HtmlNode $node, string $key, array $mapped): ?DefinitionAttrs
    {
        $value = $node->attr(self::CARRIER);
        $accepted = null;
        if ($value !== null) {
            $read = DefinitionAttrs::read($value);
            $reason = $this->fault($key, $read, $mapped);
            if ($reason !== null) {
                $this->context->ignoredCarrier($node, self::CARRIER, $reason);
            } elseif ($read !== null) {
                $accepted = $read->withHeldKeys(self::keyValues(J::attrs($mapped)));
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
     * @param array<string, mixed> $mapped
     */
    private function fault(string $key, ?DefinitionAttrs $read, array $mapped): ?string
    {
        if ($read === null) {
            return 'the value is no attribute block';
        }
        if (!self::holdsMerge($mapped, $read)) {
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
     * @param array<string, mixed> $mapped
     * @param \MarkupCarve\Carve\Import\DefinitionAttrs $read
     */
    private static function holdsMerge(array $mapped, DefinitionAttrs $read): bool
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

        return $read->lang === null || isset($mapped['lang']);
    }

    /**
     * C2-H-225: the attributes the reference keeps, those the merge needs beside the definition's: the definition classes
     * leave the front, and an id, a language and each key equal to the definition's leave too.
     *
     * @param array<string, mixed> $mapped
     * @param \MarkupCarve\Carve\Import\DefinitionAttrs $read
     *
     * @return array<string, mixed>
     */
    private static function ownAttrs(array $mapped, DefinitionAttrs $read): array
    {
        if ($read->lang !== null && ($mapped['lang'] ?? null) === $read->lang) {
            unset($mapped['lang']);
        }
        if (!isset($mapped['attrs'])) {
            return $mapped;
        }
        $element = J::attrs($mapped);
        $own = [];
        if (isset($element['id']) && $element['id'] !== $read->id) {
            $own['id'] = $element['id'];
        }
        $classes = array_slice(J::classes($element), count($read->uniqueClasses()));
        if ($classes !== []) {
            $own['classes'] = $classes;
        }
        $keyValues = array_values(array_filter(
            self::keyValues($element),
            static fn (array $pair): bool => !self::givesKey($read->keyValues, $pair),
        ));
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
    private static function givesKey(array $given, array $pair): bool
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
     * @param array<string, mixed> $node
     * @param \MarkupCarve\Carve\Import\DefinitionAttrs $read
     *
     * @return array<string, mixed>
     */
    private static function withDefinition(array $node, DefinitionAttrs $read): array
    {
        $own = J::attrs($node);
        $ownKeys = self::keyValues($own);
        $names = [];
        foreach ($ownKeys as [$name]) {
            $names[strtolower($name)] = true;
        }
        $keyValues = [
            ...array_filter($read->keyValues, static fn (array $pair): bool => !isset($names[strtolower($pair[0])])),
            ...$ownKeys,
        ];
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
            $attrs['keyValues'] = array_values($keyValues);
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
     * @param array<string, mixed> $attrs
     *
     * @return array<array{0: string, 1: string}>
     */
    private static function keyValues(array $attrs): array
    {
        $pairs = [];
        foreach (is_array($attrs['keyValues'] ?? null) ? $attrs['keyValues'] : [] as $pair) {
            if (is_array($pair) && is_string($pair[0] ?? null) && is_string($pair[1] ?? null)) {
                $pairs[] = [$pair[0], $pair[1]];
            }
        }

        return $pairs;
    }
}
