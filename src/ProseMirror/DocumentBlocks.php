<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\ProseMirror;

use MarkupCarve\Carve\Ast\DeferredDefinitions;
use MarkupCarve\Carve\Ast\NodeType;

/**
 * @phpstan-import-type EditorNode from \MarkupCarve\Carve\ProseMirror\Kit
 * @phpstan-import-type EditorNodes from \MarkupCarve\Carve\ProseMirror\Kit
 *
 * @internal
 */
final class DocumentBlocks
{
    /**
     * @var array<array{EditorNode, int|null}>
     */
    private array $pending = [];

    /**
     * @var array<int, EditorNode>
     */
    private array $children = [];

    /**
     * @var array<int|null>
     */
    private array $origins = [];

    /**
     * @var array{EditorNode, int|null}|null
     */
    private ?array $leading = null;

    public function __construct(private EditorComments $comments)
    {
    }

    public function count(): int
    {
        return count($this->pending);
    }

    /**
     * @param array<string, mixed> $node
     * @param int|null $index
     * @param string|null $pointer
     */
    public function nested(array $node, ?int $index, ?string $pointer = null): bool
    {
        if (isset($node['$host']) || !in_array($node['type'] ?? null, DeferredDefinitions::TYPES, true)) {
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
        $include = ($node['type'] ?? null) === NodeType::IncludeNode->value && is_array($node['children'] ?? null);
        $scope = $include ? new self($this->comments) : $this;
        $from = count($scope->pending);
        $changed = $scope->placeChildren($node, $pointer, $include);
        $changed = $scope->placeFallback($node, $pointer, $from) || $changed;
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
     * A fallback can repeat the children, so a definition that already moved out of them moves only once.
     *
     * @param array<string, mixed> $node
     * @param string $pointer
     * @param int $from The first definition that came from the children of this node.
     */
    private function placeFallback(array &$node, string $pointer, int $from): bool
    {
        $blocks = Kit::nodes($node['fallback'] ?? null);
        $own = count($this->pending);
        $changed = false;
        foreach ($blocks as $at => $block) {
            if ($this->place($block, $pointer)) {
                $blocks[$at] = $block;
                $changed = true;
            }
        }
        if (!$changed) {
            return false;
        }
        $node['fallback'] = $blocks;
        $moved = array_slice($this->pending, $from, $own - $from);
        $seen = array_fill_keys(array_map(serialize(...), $moved), true);
        $added = array_splice($this->pending, $own);
        foreach ($added as $definition) {
            if (!isset($seen[serialize($definition)])) {
                $this->pending[] = $definition;
            }
        }

        return true;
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
            $empty = $moved && ($child['type'] ?? null) === NodeType::Footnote->value && ($child['children'] ?? null) === [];
            if ($include) {
                $this->add($empty ? [] : [$child], null);
            } elseif ($empty || $this->nested($child, null, $pointer)) {
                $removed = true;
            } else {
                $children[] = $child;
            }
        }
        if (!$include && ($changed || $removed)) {
            $node['children'] = $removed ? $this->comments->free($children) : $children;
        }

        return $changed || $removed;
    }

    /**
     * @param int $from
     * @param array<int, EditorNode> $children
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
     * @param array<int, EditorNode> $run
     * @param int|null $index
     */
    public function add(array $run, ?int $index): void
    {
        foreach ($run as $node) {
            $this->children[] = $node;
            $origin = $node['$origin'] ?? $index;
            $this->origins[] = is_int($origin) ? $origin : null;
        }
        foreach ($this->pending as [$node, $origin]) {
            if (
                ($node['type'] ?? null) === NodeType::Frontmatter->value && !$this->leading
                && ($this->children[0]['type'] ?? null) !== NodeType::Frontmatter->value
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
     * @return array{EditorNodes, array<int|null>}
     */
    public function finish(): array
    {
        if ($this->leading !== null) {
            array_unshift($this->children, $this->leading[0]);
            array_unshift($this->origins, $this->leading[1]);
        }
        $children = $this->children;
        $this->children = [];

        return [$this->comments->free($children), $this->origins];
    }
}
