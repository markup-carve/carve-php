<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\ProseMirror;

use MarkupCarve\Carve\Ast\DeferredDefinitions;

/**
 * @internal
 */
final class DocumentBlocks
{
    /**
     * @var array<array{array<string, mixed>, int|null}>
     */
    private array $pending = [];

    /**
     * @var array<int, array<string, mixed>>
     */
    private array $children = [];

    /**
     * @var array<int|null>
     */
    private array $origins = [];

    /**
     * @var array{array<string, mixed>, int|null}|null
     */
    private ?array $leading = null;

    public function count(): int
    {
        return count($this->pending);
    }

    /**
     * @param array<string, mixed> $node
     * @param mixed $index
     * @param string|null $pointer
     */
    public function nested(array $node, mixed $index, ?string $pointer = null): bool
    {
        if (isset($node['$host']) || !DeferredDefinitions::isDefinition($node['type'] ?? null)) {
            return false;
        }
        if ($pointer !== null) {
            $node['$pointer'] ??= $pointer;
        }
        $index = $node['$origin'] ?? $index;
        $this->pending[] = [$node, is_int($index) ? $index : null];

        return true;
    }

    /**
     * @param array<string, mixed> $node
     * @param string $pointer
     */
    public function place(array &$node, string $pointer): bool
    {
        // A helper's subtree went through placement before the callback received it.
        if (isset($node['$host']) || isset($node['$pointer'])) {
            return false;
        }
        $include = ($node['type'] ?? null) === 'include' && is_array($node['children'] ?? null);
        $scope = $include ? new self() : $this;
        $changed = $scope->placeChildren($node, $pointer, $include);
        foreach (Kit::nodes($node['fallback'] ?? null) as $at => $block) {
            if ($scope->place($block, $pointer)) {
                $node['fallback'] = array_replace(Kit::nodes($node['fallback'] ?? null), [$at => $block]);
                $changed = true;
            }
        }
        if (is_array($node['caption'] ?? null)) {
            $caption = Kit::map($node['caption']);
            if ($scope->place($caption, $pointer)) {
                $node['caption'] = $caption;
                $changed = true;
            }
        }
        if ($include && $changed) {
            $scope->add([], null);
            [$node['children']] = $scope->finish();
        }

        return $changed;
    }

    /**
     * @param array<string, mixed> $node
     * @param string $pointer
     * @param bool $include
     */
    private function placeChildren(array &$node, string $pointer, bool $include): bool
    {
        $children = [];
        $changed = false;
        $removed = false;
        foreach (Kit::nodes($node['children'] ?? null) as $child) {
            $moved = $this->place($child, $pointer);
            $changed = $changed || $moved;
            $empty = $moved && ($child['type'] ?? null) === 'footnote' && ($child['children'] ?? null) === [];
            if ($include) {
                $this->add($empty ? [] : [$child], null);
            } elseif ($empty || $this->nested($child, null, $pointer)) {
                $removed = true;
            } else {
                $children[] = $child;
            }
        }
        if (!$include && ($changed || $removed)) {
            $node['children'] = $removed ? EditorComments::free($children) : $children;
        }

        return $changed || $removed;
    }

    /**
     * @param int $from
     * @param array<int, array<string, mixed>> $children
     */
    public function appendDefinitions(int $from, array &$children): void
    {
        $end = count($this->pending);
        for ($i = $from; $i < $end; $i++) {
            [$definition, $origin] = $this->pending[$i];
            $definition['$origin'] = $origin;
            $children[] = $definition;
        }
        while ($end-- > $from) {
            array_pop($this->pending);
        }
    }

    /**
     * @param array<int, array<string, mixed>> $run
     * @param mixed $index
     */
    public function add(array $run, mixed $index): void
    {
        foreach ($run as $node) {
            $this->children[] = $node;
            $origin = $node['$origin'] ?? $index;
            $this->origins[] = is_int($origin) ? $origin : null;
        }
        foreach ($this->pending as [$node, $origin]) {
            if (
                ($node['type'] ?? null) === 'frontmatter' && !$this->leading && ($this->children[0]['type'] ?? null) !== 'frontmatter'
                && ($origin ?? 0) <= 0
            ) {
                $this->leading = [$node, $origin];

                continue;
            }
            $this->children[] = $node;
            $this->origins[] = $origin;
        }
        $this->pending = [];
    }

    /**
     * @return array{array<int, array<string, mixed>>, array<int|null>}
     */
    public function finish(): array
    {
        if ($this->leading !== null) {
            array_unshift($this->children, $this->leading[0]);
            array_unshift($this->origins, $this->leading[1]);
        }
        $children = $this->children;
        $this->children = [];

        return [EditorComments::free($children), $this->origins];
    }
}
