<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\ProseMirror;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Resolve\Resolver;

/**
 * @phpstan-import-type CallbackTree from \MarkupCarve\Carve\ProseMirror\ProseMirrorToCarve as EditorNode
 *
 * @internal
 */
final class EditorReferences
{
    /**
     * @var array<string, true>
     */
    private array $keys = [];

    /**
     * @var list<\Closure(\MarkupCarve\Carve\Resolve\Resolver): void>
     */
    private array $pending = [];

    public function __construct(private InlineEdits $edits, private ParagraphRole $roles, private ?self $outer = null)
    {
    }

    public function define(string $type, mixed $key): void
    {
        $prefix = match ($type) {
            NodeType::LinkReferenceDefinition->value => 'link:',
            NodeType::AbbreviationDef->value => 'abbr:',
            default => null,
        };
        if ($prefix !== null) {
            $this->keys[$prefix . Kit::str($key)] = true;
        }
    }

    private function resolves(string $name): bool
    {
        return isset($this->keys[$name]) || ($this->outer?->resolves($name) ?? false);
    }

    /**
     * @param array<array-key, mixed> $node
     */
    private function name(array $node): ?string
    {
        $namespace = match ($node['type'] ?? null) {
            NodeType::Link->value, NodeType::Image->value => 'link',
            NodeType::Abbreviation->value => 'abbr',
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
        $name = $this->name(['type' => 'link'] + $fields);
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

        return Kit::map($node);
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
        $name = $this->name($node);
        $defined = $held === true || isset($positions[$at]);
        if (!$load) {
            $field = $this->destinationField(Kit::str($node['type'] ?? null));
            if ($field !== null && is_string($node[$field] ?? null)) {
                $node[$field] = $this->edits->destination($node[$field], $name !== null && !$defined);
            }
        }
        $image = false;
        if ($name !== null) {
            if ($load && $this->resolves($name)) {
                $positions[$at] = true;
            } elseif (!$load && !$this->resolves($name)) {
                $image = $this->missing($node, $defined);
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

    private function destinationField(string $type): ?string
    {
        return match ($type) {
            NodeType::Link->value, NodeType::LinkReferenceDefinition->value => 'href',
            NodeType::Image->value => 'src',
            default => null,
        };
    }

    /**
     * @phpstan-param EditorNode $node
     *
     * @param array<array-key, array|bool|float|int|string|null|object> $node
     * @param bool $defined
     */
    private function missing(array &$node, bool $defined): bool
    {
        if ($defined) {
            return $this->detachOne($node);
        }
        if ($node['type'] !== NodeType::Link->value || !isset($node['href']) || ($node['refForm'] ?? null) === 'shortcut') {
            return false;
        }
        $root = $this;
        while ($root->outer !== null) {
            $root = $root->outer;
        }
        $root->pending[] = function (Resolver $resolver) use (&$node): void {
            $href = $resolver->headingForKey(Kit::str($node['key']));
            if ($href !== null) {
                $node['href'] = $href;

                return;
            }
            $node['href'] = strtr(Kit::str($node['href']), [' ' => '%20', "\t" => '%09', "\n" => '%0A']);
            $this->detachOne($node);
        };

        return false;
    }

    /**
     * @phpstan-param EditorNode $tree
     *
     * @param array<array-key, array|bool|float|int|string|null|object> $tree
     */
    public function refresh(array &$tree): void
    {
        if ($this->pending === []) {
            return;
        }
        $resolver = (new EditorHeadings())->resolve($tree);
        foreach ($this->pending as $update) {
            $update($resolver);
        }
        $this->pending = [];
    }

    /**
     * @param array<array-key, mixed> $node
     */
    private function scope(array $node): self
    {
        $inner = ($node['type'] ?? null) === NodeType::IncludeNode->value ? new self($this->edits, $this->roles, $this) : $this;
        if ($inner !== $this || ($node['type'] ?? null) === NodeType::Document->value) {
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
        $inCaption = ($node['type'] ?? null) === NodeType::Caption->value;
        foreach (['children', 'title'] as $field) {
            if (!is_array($node[$field] ?? null)) {
                continue;
            }
            foreach ($node[$field] as &$child) {
                if (is_array($child)) {
                    $changed = $this->visit($child, $positions, $at, $load, $inCaption) || $changed;
                }
            }
            unset($child);
        }
        if (is_array($node['caption'] ?? null)) {
            $this->visit($node['caption'], $positions, $at, $load);
        }
        if ($changed && ($node['type'] ?? null) === NodeType::Paragraph->value) {
            $node = $this->roles->apply(Kit::map($node), $caption, isset($node['caption']));
        }
    }

    /**
     * @param array<array-key, mixed> $node
     */
    private function detachOne(array &$node): bool
    {
        if (($node['type'] ?? null) === NodeType::Abbreviation->value) {
            $this->edits->asText($node);
        } elseif (isset($node['href']) || isset($node['src'])) {
            unset($node['key'], $node['namespace'], $node['refForm']);

            return ($node['type'] ?? null) === NodeType::Image->value;
        }

        return false;
    }
}
