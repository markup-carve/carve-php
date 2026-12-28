<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Text;

/**
 * C2-W-117, C2-W-124: the nodes and texts of a cell that its source does not give back in that cell. Of a node that reads
 * back with other content, that content is named.
 *
 * @internal
 */
final readonly class MissingContent
{
    public function __construct(private NodeRead $read, private CellPrints $prints, private LossEntry $entries = new LossEntry())
    {
    }

    /**
     * @param array<\MarkupCarve\Carve\Writer\CellItem> $items
     * @param array<\MarkupCarve\Carve\Writer\CellItem> $back
     * @param array<string, true> $named The paths that a report names. Of two equal nodes, the one in it is the lost one.
     *
     * @return array<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    public function of(array $items, array $back, array $named = []): array
    {
        $lost = $this->prints->lost($items);
        $texts = '';
        $others = [];
        $prints = [];
        foreach ($back as $at => $item) {
            if ($item->node instanceof Text) {
                $texts .= "\n" . $item->node->value;
            } else {
                $others[$at] = $item;
                $prints[$this->prints->without($item->node, $lost)][] = $at;
            }
        }
        $losses = [];
        $open = [];
        $first = array_filter($items, static fn (CellItem $item): bool => array_intersect_key($item->origins, $named) === []);
        foreach ($first + $items as $item) {
            if ($item->node instanceof Text) {
                array_push($losses, ...$this->texts($item, $texts));

                continue;
            }
            $print = $this->prints->without($item->node, $lost);
            $same = isset($prints[$print]) ? array_shift($prints[$print]) : null;
            if ($same === null) {
                $open[] = $item;
            } else {
                unset($others[$same]);
            }
        }
        foreach ($open as $item) {
            array_push($losses, ...$this->node($item, $others, $named));
        }

        return $losses;
    }

    /**
     * @return array<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    private function texts(CellItem $item, string $texts): array
    {
        $losses = [];
        foreach ($item->origins as $path => $node) {
            $value = trim(str_replace(["\n", "\0"], [' ', "\u{FFFD}"], $this->read->value($node)), " \t");
            if ($value !== '' && !str_contains($texts, $value)) {
                $losses[] = $this->entries->field($node, $path, 'value');
            }
        }

        return $losses;
    }

    /**
     * @param \MarkupCarve\Carve\Writer\CellItem $item
     * @param array<\MarkupCarve\Carve\Writer\CellItem> $others The nodes of the source that no other node stands for.
     * @param array<string, true> $named
     *
     * @return array<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    private function node(CellItem $item, array &$others, array $named): array
    {
        $losses = [];
        foreach ($item->origins as $path => $node) {
            $inner = [];
            foreach ($others as $at => $other) {
                if ($other->node::class === $item->node::class && $this->read->childList($node) !== []) {
                    unset($others[$at]);
                    $inner = $this->of($this->content($node, $path, $item->lost), $this->content($other->node, ''), $named);

                    break;
                }
            }
            array_push($losses, ...($inner === [] ? [$this->entries->node($node, $path)] : $inner));
        }

        return $losses;
    }

    /**
     * @return array<\MarkupCarve\Carve\Writer\CellItem>
     */
    private function content(Node $node, string $path, ?LostFields $lost = null): array
    {
        return (new CellForms($this->read))->cell($this->read->childList($node), $path . '/children', $lost);
    }
}
