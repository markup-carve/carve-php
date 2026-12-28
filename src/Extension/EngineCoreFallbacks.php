<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Resolve\PlainText;
use function in_array;
use function is_array;

/**
 * C2-X-022: a fallback holds no extension node, so a claimed body copied into one gives each of its unqualified inline
 * extensions as the span the renderer writes for it (C2-A-124). The qualified nodes a transform creates in its slots,
 * as the tabs of a group, are checked too.
 *
 * @internal
 */
final readonly class EngineCoreFallbacks
{
    public function lower(Node $node): void
    {
        $fallback = $node->f['fallback'] ?? null;
        if (is_array($fallback)) {
            $root = new Node('div', PlainText::nodes($fallback));
            $found = false;
            Apparatus::walk($root, function (Node $child) use (&$found): ?bool {
                $found = $found || $this->coreExtension($child);

                return $found ? false : null;
            });
            if ($found) {
                $root->children = array_map(Extensions::copy(...), $root->children ?? []);
                Apparatus::walk($root, $this->lowered(...));
                $node->f['fallback'] = $root->children;
            }
        }
        foreach (is_array($node->f['slots'] ?? null) ? $node->f['slots'] : [] as $list) {
            foreach (PlainText::nodes($list) as $child) {
                $name = PlainText::str($child->f['name'] ?? '');
                if (in_array($child->kind, [NodeType::BlockExtension, NodeType::InlineExtension], true) && str_contains($name, '.')) {
                    $this->lower($child);
                }
            }
        }
    }

    private function coreExtension(Node $node): bool
    {
        return $node->kind === NodeType::InlineExtension && !str_contains(PlainText::str($node->f['name'] ?? ''), '.');
    }

    private function lowered(Node $node): ?Node
    {
        if (!$this->coreExtension($node)) {
            return null;
        }
        $inner = new Node('div', $node->children ?? []);
        Apparatus::walk($inner, $this->lowered(...));
        $span = new Node('span', $inner->children);
        $own = $node->attrs();
        $attrs = $own instanceof Attrs ? clone $own : new Attrs();
        $attrs->classes = ['ext-' . PlainText::str($node->f['name'] ?? ''), ...$attrs->classes];
        $span->f['attrs'] = $attrs;
        foreach (['lang', 'dir'] as $field) {
            if (isset($node->f[$field])) {
                $span->f[$field] = $node->f[$field];
            }
        }
        $span->start = $node->start;
        $span->end = $node->end;

        return $span;
    }
}
