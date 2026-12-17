<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\ProseMirror;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\EngineOptions;
use MarkupCarve\Carve\Json\TreeDecoder;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Resolve\Resolver;

/**
 * Only headings, reserved ids and note order contribute to heading lookup.
 *
 * @phpstan-import-type CallbackTree from \MarkupCarve\Carve\ProseMirror\ProseMirrorToCarve as EditorNode
 *
 * @internal
 */
final class EditorHeadings
{
    /**
     * @var list<\Closure(): void>
     */
    private array $updates = [];

    /**
     * @phpstan-param EditorNode $tree
     *
     * @param array<array-key, array|bool|float|int|string|null|object> $tree
     */
    public function resolve(array &$tree): Resolver
    {
        $document = Node::of(NodeType::Document, []);
        $this->collect($tree, $document);
        $resolver = Resolver::resolve($document, null, EngineOptions::from([]));
        foreach ($this->updates as $update) {
            $update();
        }

        return $resolver;
    }

    /**
     * @phpstan-param EditorNode $node
     *
     * @param array<array-key, array|bool|float|int|string|null|object> $node
     * @param \MarkupCarve\Carve\Node $parent
     */
    private function collect(array &$node, Node $parent): void
    {
        $type = $node['type'] ?? null;
        if ($type === NodeType::Heading->value || $type === NodeType::FootnoteRef->value) {
            $this->target($node, $parent);

            return;
        }
        if ($type === NodeType::Footnote->value || isset(Kit::map($node['attrs'] ?? null)['id'])) {
            $shell = TreeDecoder::fromArray(Kit::map(array_diff_key($node, array_flip(['children', 'title', 'caption']))));
            if ($shell !== null) {
                $parent->children[] = $shell;
                $parent = $shell;
            }
        }
        foreach (['title', 'children'] as $field) {
            if (is_array($node[$field] ?? null)) {
                foreach ($node[$field] as &$child) {
                    if (is_array($child)) {
                        $this->collect($child, $parent);
                    }
                }
                unset($child);
            }
        }
        if (is_array($node['caption'] ?? null)) {
            $this->collect($node['caption'], $parent);
        }
    }

    /**
     * @phpstan-param EditorNode $node
     *
     * @param array<array-key, array|bool|float|int|string|null|object> $node
     * @param \MarkupCarve\Carve\Node $parent
     */
    private function target(array &$node, Node $parent): void
    {
        $copy = TreeDecoder::fromArray(Kit::map($node));
        if ($copy !== null) {
            $parent->children[] = $copy;
            if ($copy->kind === NodeType::Heading) {
                $this->updates[] = function () use (&$node, $copy): void {
                    unset($node['generatedId']);
                    if (isset($copy->f['generatedId'])) {
                        $node['generatedId'] = $copy->f['generatedId'];
                    }
                };
            }
        }
    }
}
