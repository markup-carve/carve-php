<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\ProseMirror;

/**
 * @internal
 */
final class EditorReferences
{
    /**
     * @var array<string, true>
     */
    private array $keys = [];

    public function __construct(private ?self $outer = null)
    {
    }

    public function define(string $type, mixed $key): void
    {
        if ($type === 'link_reference_definition' || $type === 'abbreviation_def') {
            $this->keys[($type === 'abbreviation_def' ? 'abbr:' : 'link:') . Kit::str($key)] = true;
        }
    }

    private function resolves(string $name): bool
    {
        return isset($this->keys[$name]) || ($this->outer?->resolves($name) ?? false);
    }

    /**
     * @param array<array-key, mixed> $node
     */
    private static function name(array $node): ?string
    {
        $namespace = match ($node['type'] ?? null) {
            'link', 'image' => 'link',
            'abbreviation' => 'abbr',
            default => null,
        };
        if ($namespace === null || !isset($node['key']) || ($node['namespace'] ?? $namespace) !== $namespace) {
            return null;
        }

        return $namespace . ':' . Kit::str($node['key']);
    }

    /**
     * @param array<string, mixed> $fields
     *
     * @return array<string, mixed>
     */
    public function mark(array $fields): array
    {
        $name = self::name(['type' => 'link'] + $fields);
        if ($name !== null && $this->resolves($name)) {
            $fields['$defined'] = true;
        }

        return $fields;
    }

    /**
     * @param array<string, mixed> $node
     *
     * @return array<string, mixed>
     */
    public function held(array $node): array
    {
        $positions = [];
        $at = 0;
        $this->visit($node, $positions, $at, true);
        if ($positions !== []) {
            $node['$defined'] = array_keys($positions);
        }

        return $node;
    }

    /**
     * @param array<array-key, mixed> $tree
     */
    public function detach(array &$tree): void
    {
        $positions = [];
        $at = 0;
        $this->visit($tree, $positions, $at, false);
    }

    /**
     * @param array<array-key, mixed> $node
     * @param array<int, true> $positions
     * @param int $at
     * @param bool $load
     * @param bool $caption
     */
    private function visit(array &$node, array &$positions, int &$at, bool $load, bool $caption = false): bool
    {
        if (isset($node['$host'])) {
            return false;
        }
        $held = $node['$defined'] ?? null;
        unset($node['$defined']);
        if (is_array($held)) {
            $positions = array_fill_keys(array_filter($held, 'is_int'), true);
            $at = 0;
        }
        $name = self::name($node);
        $image = false;
        if ($name !== null) {
            if ($load && $this->resolves($name)) {
                $positions[$at] = true;
            } elseif (!$load && ($held === true || isset($positions[$at])) && !$this->resolves($name)) {
                $image = self::detachOne($node);
            }
            $at++;
        }
        $inner = $this->scope($node);
        $inner->descend($node, $positions, $at, $load, $caption);
        if (is_array($held)) {
            $positions = [];
        }

        return $image;
    }

    /**
     * @param array<array-key, mixed> $node
     */
    private function scope(array $node): self
    {
        $inner = ($node['type'] ?? null) === 'include' ? new self($this) : $this;
        if ($inner !== $this || ($node['type'] ?? null) === 'document') {
            foreach (Kit::nodes($node['children'] ?? null) as $child) {
                $inner->define(Kit::str($child['type'] ?? null), $child['key'] ?? null);
            }
        }

        return $inner;
    }

    /**
     * @param array<array-key, mixed> $node
     * @param array<int, true> $positions
     * @param int $at
     * @param bool $load
     * @param bool $caption
     */
    private function descend(array &$node, array &$positions, int &$at, bool $load, bool $caption): void
    {
        $changed = false;
        foreach (['children', 'title'] as $field) {
            if (!is_array($node[$field] ?? null)) {
                continue;
            }
            foreach ($node[$field] as &$child) {
                if (is_array($child)) {
                    $changed = $this->visit($child, $positions, $at, $load, ($node['type'] ?? null) === 'caption') || $changed;
                }
            }
            unset($child);
        }
        if (is_array($node['caption'] ?? null)) {
            $this->visit($node['caption'], $positions, $at, $load);
        }
        if ($changed && ($node['type'] ?? null) === 'paragraph') {
            $node = ParagraphRole::apply(Kit::map($node), $caption);
        }
    }

    /**
     * @param array<array-key, mixed> $node
     */
    private static function detachOne(array &$node): bool
    {
        if (($node['type'] ?? null) === 'abbreviation') {
            InlineEdits::asText($node);
        } elseif (isset($node['href']) || isset($node['src'])) {
            unset($node['key'], $node['namespace'], $node['refForm']);

            return ($node['type'] ?? null) === 'image';
        }

        return false;
    }
}
