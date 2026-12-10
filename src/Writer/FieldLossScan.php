<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Value\NodeSlots;
use MarkupCarve\Carve\Json\TreeDepth;

/**
 * C2-M-074, C2-W-117: reports each field of `UNSPELLED_FIELDS` and each `dir` a node carries, at any depth. An array
 * is a container (a list, `slots`), walked as `TreeDepth` walks it. Paths are kept as a step stack and spelled only
 * for a loss.
 *
 * @internal
 */
final class FieldLossScan
{
    /**
     * The fields Carve source cannot spell, by node type.
     *
     * @var array<string, array<string>>
     */
    private const UNSPELLED_FIELDS = [
        'caption' => ['attrs', 'lang'],
        'definition_term' => ['attrs', 'lang'],
        'definition_description' => ['attrs', 'lang'],
        'image' => ['longDescription'],
    ];

    /**
     * The node fields the scan does not walk: they hold no node.
     *
     * @var array<string, true>
     */
    private const UNWALKED_FIELDS = TreeDepth::OPAQUE_FIELDS + ['attrs' => true, 'pos' => true, 'metadata' => true];

    /**
     * The walked fields of each node class, in `NodeRead::walkedValues()` order.
     *
     * @var array<class-string, array<int, string>>
     */
    private array $fields = [];

    /**
     * @var array<int, string> The path steps of the node being read.
     */
    private array $steps = [];

    public function __construct(private State $w)
    {
    }

    /**
     * @param array<mixed> $children The document's children.
     */
    public function scan(array $children): void
    {
        $this->steps = ['children'];
        $this->list($children);
    }

    /**
     * @param array<mixed> $nodes Nodes, or lists and maps of them.
     */
    private function list(array $nodes): void
    {
        $depth = count($this->steps);
        foreach ($nodes as $at => $node) {
            if ($node instanceof Node) {
                $this->steps[$depth] = (string)$at;
                $this->node($node);
            } elseif (is_array($node)) {
                $this->steps[$depth] = (string)$at;
                $this->list($node);
            }
        }
        unset($this->steps[$depth]);
    }

    private function node(Node $node): void
    {
        $type = $node->type()->value;
        foreach (self::UNSPELLED_FIELDS[$type] ?? [] as $field) {
            if (isset($node->{$field})) {
                $this->w->lose($this->path(), $type, $field);
            }
        }
        if (isset($node->dir) && !(isset(Inline::NO_HOSTS[$type]) && (isset($node->attrs) || isset($node->lang)))) {
            $this->w->lose($this->path(), $type, 'dir');
        }
        $depth = count($this->steps);
        foreach ($this->fields[$node::class] ??= $this->fieldsOf($node) as $field) {
            $value = $node->{$field};
            if ($value instanceof NodeSlots) {
                $value = $value->items;
            }
            if ($value instanceof Node) {
                $this->steps[$depth] = $field;
                $this->node($value);
            } elseif (is_array($value)) {
                $this->steps[$depth] = $field;
                $this->list($value);
            }
        }
        unset($this->steps[$depth]);
    }

    private function path(): string
    {
        return '/' . implode('/', $this->steps);
    }

    /**
     * @return array<int, string>
     */
    private function fieldsOf(Node $node): array
    {
        return array_values(array_filter(
            $this->w->read->walkFields($node),
            static fn (string $field): bool => !isset(self::UNWALKED_FIELDS[$field]),
        ));
    }
}
