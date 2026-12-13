<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

/**
 * Turn implicit Djot heading references with nested links into direct links when their source form cannot read back.
 *
 * @internal
 */
final class NestedHeadingReferences
{
    /**
     * @var array<string, true>
     */
    private array $converted = [];

    /**
     * @param array<string, true> $authoredKeys
     */
    public function __construct(private readonly array $authoredKeys)
    {
    }

    /**
     * @template T
     *
     * @param array<T> $blocks
     */
    public function apply(array &$blocks): void
    {
        $this->rewrite($blocks);
        if ($this->converted === []) {
            return;
        }
        $used = [];
        $this->collectKeys($blocks, $used);
        $blocks = array_values(array_filter($blocks, function ($block) use ($used): bool {
            if (!is_array($block)) {
                return true;
            }
            $key = $block['key'] ?? null;

            return !(($block['type'] ?? null) === 'link_reference_definition' && is_string($key)
                && isset($this->converted[$key]) && !isset($used[$key])
            );
        }));
    }

    /**
     * @template T
     *
     * @param array<T> $values
     */
    private function rewrite(array &$values): void
    {
        foreach ($values as &$value) {
            if (!is_array($value)) {
                continue;
            }
            $key = $value['key'] ?? null;
            $children = $value['children'] ?? null;
            if (
                ($value['type'] ?? null) === 'link' && isset($value['refForm'], $value['href'])
                && is_string($key) && preg_match('/^%%(?:\s|$)/u', $key) === 1
                && !isset($this->authoredKeys[$key])
                && is_array($children) && $this->hasNestedLink($children)
            ) {
                $this->converted[$key] = true;
                unset($value['refForm'], $value['key'], $value['namespace']);
            }
            $this->rewrite($value);
        }
        unset($value);
    }

    /**
     * @template T
     *
     * @param array<T> $values
     */
    private function hasNestedLink(array $values): bool
    {
        foreach ($values as $value) {
            if (!is_array($value)) {
                continue;
            }
            if (($value['type'] ?? null) === 'link' || $this->hasNestedLink($value)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @template T
     *
     * @param array<T> $values
     * @param array<string, true> $used
     */
    private function collectKeys(array $values, array &$used): void
    {
        foreach ($values as $value) {
            if (!is_array($value)) {
                continue;
            }
            $key = $value['key'] ?? null;
            if (in_array($value['type'] ?? null, ['link', 'image'], true) && is_string($key)) {
                $used[$key] = true;
            }
            $this->collectKeys($value, $used);
        }
    }
}
