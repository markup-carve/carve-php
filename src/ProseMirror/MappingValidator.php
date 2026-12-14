<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\ProseMirror;

use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\OptionErrorReason;

/**
 * Validates a host mapping once, before either bridge direction uses it.
 *
 * @internal
 */
final class MappingValidator
{
    /**
     * @param array<array-key, mixed>|null $mapping
     */
    public function __construct(private readonly ?array $mapping)
    {
    }

    /**
     * @throws \MarkupCarve\Carve\CarveOptionError
     *
     * @return array{
     *     nodes: array<string, \MarkupCarve\Carve\ProseMirror\MappingEntry>,
     *     marks: array<string, \MarkupCarve\Carve\ProseMirror\MappingEntry>,
     * }
     */
    public function entries(): array
    {
        $out = ['nodes' => [], 'marks' => []];
        if ($this->mapping === null) {
            return $out;
        }
        foreach (array_keys($this->mapping) as $key) {
            if ($key !== 'nodes' && $key !== 'marks') {
                throw new CarveOptionError(
                    'mapping',
                    sprintf('unknown key "%s"; pass the table itself to the constructor (new ProseMirrorRenderer($mapping))', $key),
                    OptionErrorReason::UnknownOption,
                    '/' . str_replace(['~', '/'], ['~0', '~1'], (string)$key),
                );
            }
        }
        foreach (['nodes', 'marks'] as $kind) {
            $entries = array_key_exists($kind, $this->mapping) ? $this->mapping[$kind] : [];
            if (!is_array($entries)) {
                throw new CarveOptionError('mapping', sprintf('"%s" must be a map of MappingEntry objects', $kind));
            }
            foreach ($entries as $name => $entry) {
                $out[$kind][(string)$name] = $this->entry($kind, (string)$name, $entry);
            }
        }

        return $out;
    }

    /**
     * @throws \MarkupCarve\Carve\CarveOptionError
     */
    private function entry(string $kind, string $name, mixed $entry): MappingEntry
    {
        $path = '/' . $kind . '/' . str_replace(['~', '/'], ['~0', '~1'], $name);
        $what = $kind === 'marks' ? 'mark' : 'node';
        if (!$entry instanceof MappingEntry) {
            throw new CarveOptionError('mapping', sprintf('the %s "%s" must be a MappingEntry object', $what, $name), below: $path);
        }
        if ($entry->as !== null) {
            $this->declared($kind, $name, $what, $entry, $path);
        } elseif ($entry->toTree === null && $entry->fromTree === null) {
            throw new CarveOptionError('mapping', sprintf('the %s "%s" needs toTree or fromTree', $what, $name), below: $path);
        }
        $nextIndex = 0;
        foreach (array_keys($entry->ignoredAttributes) as $index) {
            if ($index !== $nextIndex++) {
                throw new CarveOptionError('mapping', sprintf('the %s "%s" needs a list of ignoredAttributes', $what, $name), below: $path);
            }
        }
        if (array_diff(array_map('gettype', $entry->ignoredAttributes), ['string']) !== []) {
            throw new CarveOptionError('mapping', sprintf('the %s "%s" needs a list of ignoredAttributes', $what, $name), below: $path);
        }
        foreach ($entry->ignoredAttributes as $attribute) {
            if (
                $attribute === '' || $attribute === 'carve'
                || in_array($attribute, $entry->attributes ?? [], true)
            ) {
                throw new CarveOptionError('mapping', sprintf('the %s "%s" has an invalid ignored attribute', $what, $name), below: $path);
            }
        }
        if (count($entry->ignoredAttributes) !== count(array_unique($entry->ignoredAttributes))) {
            throw new CarveOptionError('mapping', sprintf('the %s "%s" needs distinct ignoredAttributes', $what, $name), below: $path);
        }

        return $entry;
    }

    /**
     * @throws \MarkupCarve\Carve\CarveOptionError
     */
    private function declared(string $kind, string $name, string $what, MappingEntry $entry, string $path): void
    {
        $isMark = $kind === 'marks';
        $attributes = $entry->attributes;
        $names = is_array($attributes) && array_is_list($attributes)
            ? array_values(array_filter($attributes, 'is_string')) : null;
        if (
            ($isMark && $entry->as !== Placement::Inline)
            || $entry->class === '' || $names === null || $names !== $attributes
        ) {
            throw new CarveOptionError('mapping', sprintf(
                'the %s "%s" needs "as" (%s), a "class" and string "attributes", or "toTree" and "fromTree"',
                $what,
                $name,
                $isMark ? 'span' : 'span or div',
            ), below: $path);
        }
        foreach ($names as $attribute) {
            if ($isMark && $attribute === 'carve') {
                throw new CarveOptionError('mapping', sprintf(
                    'the mark "%s" cannot keep the attribute "carve": it is reserved for source metadata',
                    $name,
                ), below: $path);
            }
            if (preg_match('/^(?:id|class)$/iD', $attribute) === 1) {
                throw new CarveOptionError('mapping', sprintf(
                    'the %s "%s" cannot keep the attribute "%s": '
                        . 'Carve folds a key named id or class into the node\'s id and classes (C2-A-034). '
                        . 'Map it with toTree and fromTree, for example as data-id.',
                    $what,
                    $name,
                    $attribute,
                ), below: $path);
            }
        }
    }
}
