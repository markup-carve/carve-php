<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Text;

/**
 * A copy of a table row or cell with other nodes in place of some inline nodes of its cells.
 *
 * @internal
 */
final readonly class ReplacedNodes
{
    /**
     * The fields that hold the inline nodes of a cell.
     *
     * @var list<string>
     */
    private const FIELDS = ['children', 'fallback', 'pairs', 'base', 'annotation'];

    public function __construct(private NodeRead $read)
    {
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     * @param array<string, \MarkupCarve\Carve\Ast\Node> $by The new nodes by path.
     */
    public function in(Node $node, string $path, array $by): Node
    {
        $lists = [];
        foreach ($node instanceof Text ? [] : self::FIELDS as $field) {
            $list = $this->read->nodes($node, $field) ?? [];
            $changed = [];
            foreach ($list as $at => $child) {
                $here = $path . '/' . $field . '/' . $at;
                $changed[$at] = $by[$here] ?? $this->in($child, $here, $by);
            }
            if ($changed !== $list) {
                $lists[$field] = $changed;
            }
        }

        return $lists === [] ? $node : $this->read->with($node, $lists);
    }
}
