<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\ProseMirror;

use MarkupCarve\Carve\Ast\Generated\Paragraph;
use MarkupCarve\Carve\Carve;

/**
 * Mentions and tags the editor names by `id` or `label`, read back as the node their source parses to.
 *
 * @internal
 */
final class NamedAtoms
{
    /**
     * The tree node `@name` or `#name` parses to, by that source; null when it does not parse to one such node.
     *
     * @var array<string, array<string, mixed>|null>
     */
    private array $spelled = [];

    /**
     * A stock or 0.1 mention or tag: named by `id`, else `label`. A name the grammar does not read back as one such
     * node is written as text with its sigil, as the 0.1 bridge did.
     *
     * @param array<string, mixed> $attrs
     * @param string $sigil
     * @param string $type
     * @param string $field
     *
     * @return array<string, mixed>
     */
    public function named(array $attrs, string $sigil, string $type, string $field): array
    {
        $id = $this->nameOf($attrs['id'] ?? null, $sigil);
        $label = $this->nameOf($attrs['label'] ?? null, $sigil);

        return $this->lookup($sigil, $type, $field, $id !== '' ? $id : $label)
            ?? ['type' => 'text', 'value' => $sigil . ($label !== '' ? $label : $id)];
    }

    /**
     * The name attributes `named()` writes: the label when there is no id; both when they are equal; else the id when
     * it spells the node and the label when the node falls back to the label as text.
     *
     * @param array<string, mixed> $attrs
     * @param string $sigil
     * @param string $type
     * @param string $field
     *
     * @return array<string>
     */
    public function carried(array $attrs, string $sigil, string $type, string $field): array
    {
        $id = $this->nameOf($attrs['id'] ?? null, $sigil);
        $label = $this->nameOf($attrs['label'] ?? null, $sigil);
        if ($id === '' || $label === $id) {
            return $id === '' ? ['label'] : ['id', 'label'];
        }

        return $label === '' || $this->lookup($sigil, $type, $field, $id) !== null ? ['id'] : ['label'];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function lookup(string $sigil, string $type, string $field, string $name): ?array
    {
        if (!array_key_exists($sigil . $name, $this->spelled)) {
            $this->spelled[$sigil . $name] = $this->spelled($sigil . $name, $type, $field, $name);
        }

        return $this->spelled[$sigil . $name];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function spelled(string $source, string $type, string $field, string $name): ?array
    {
        $blocks = Carve::parse($source, null, false)->children;
        $inlines = count($blocks) === 1 && $blocks[0] instanceof Paragraph ? $blocks[0]->children : [];
        if (count($inlines) !== 1 || $inlines[0]->type()->value !== $type) {
            return null;
        }
        $node = (new TreeJson())->clean($inlines[0]);

        return ($node[$field] ?? null) === $name ? $node : null;
    }

    /**
     * A name attribute as a string without its leading sigil; '' for anything else.
     */
    public function nameOf(mixed $value, string $sigil): string
    {
        if (!is_string($value)) {
            return '';
        }

        return $sigil !== '' && str_starts_with($value, $sigil) ? substr($value, strlen($sigil)) : $value;
    }
}
