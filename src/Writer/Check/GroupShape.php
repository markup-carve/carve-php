<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use MarkupCarve\Carve\Ast\NodeType;

/**
 * The nodes of a group in document order. Equal prints can split their text at other places, so a loss names the same
 * node of two groups only where their outlines are equal too.
 *
 * @internal
 */
final class GroupShape
{
    /**
     * @var list<\MarkupCarve\Carve\Writer\Check\Node>
     */
    private array $nodes = [];

    /**
     * The type, the text length and the slots of each node, and the print of a text after a text: the print of the group
     * joins the two and drops the fields of the second. The print has no `segments` either, and no source record, so a
     * node with a record has its path, which no other group shares.
     */
    public readonly string $outline;

    /**
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     */
    public function __construct(array $group)
    {
        $outline = '';
        $afterText = false;
        $pending = array_reverse($group);
        while (($node = array_pop($pending)) !== null) {
            $this->nodes[] = $node;
            $outline .= $node->type . ' ' . strlen($node->value ?? '');
            $text = $node->kind === NodeType::Text;
            $outline .= $text && $afterText ? ' ' . $node->print() : '';
            $afterText = $text;
            $outline .= $node->isCoreSource() ? ' ' . $node->path : '';
            $segments = $node->field('segments');
            $outline .= $segments === null ? '' : ' ' . serialize($segments);
            foreach (array_reverse($node->slotLists()) as $name => $list) {
                $outline .= " {$name}:" . count($list);
                array_push($pending, ...array_reverse($list));
            }
            $outline .= "\n";
        }
        $this->outline = $outline;
    }

    /**
     * The losses by the place of their node, or null where the group does not hold one of the nodes.
     *
     * @param list<array{\MarkupCarve\Carve\Writer\Check\Node, string|null}> $losses
     *
     * @return list<array{int, string|null}>|null
     */
    public function places(array $losses): ?array
    {
        $at = [];
        foreach ($this->nodes as $place => $node) {
            $at[spl_object_id($node)] = $place;
        }
        $places = [];
        foreach ($losses as [$node, $field]) {
            $place = $at[spl_object_id($node)] ?? null;
            if ($place === null) {
                return null;
            }
            $places[] = [$place, $field];
        }

        return $places;
    }

    public function node(int $place): Node
    {
        return $this->nodes[$place];
    }
}
