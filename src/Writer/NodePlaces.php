<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Abbreviation;
use MarkupCarve\Carve\Ast\Node\Text;

/**
 * Which of several equal nodes of a leaf stand in the leaf read back: those with the same text beside them.
 *
 * @internal
 */
final class NodePlaces
{
    /**
     * How many bytes before and behind a node are compared, the closest match first. The fixed list keeps the cost linear.
     *
     * @var array<array{int, int}>
     */
    private const SIZES = [[16, 16], [8, 8], [4, 4], [2, 2], [1, 1], [8, 0], [0, 8], [2, 0], [0, 2]];

    private readonly NodeRead $read;

    private ?LeafText $heldText = null;

    private ?LeafText $backText = null;

    public function __construct(private readonly WrittenLeaf $held, private readonly WrittenLeaf $back)
    {
        $this->read = new NodeRead();
    }

    /**
     * @param array<string> $held Paths of equal nodes.
     * @param array<string> $back Those of the nodes read back that are equal to them.
     *
     * @return array<string, string> One of `$back` for each of `$held`, as far as there are enough.
     */
    public function pairs(array $held, array $back): array
    {
        if (count($held) <= count($back)) {
            return array_combine($held, array_slice($back, 0, count($held)));
        }
        if ($back === []) {
            return [];
        }
        $this->heldText ??= $this->textOf($this->held);
        $this->backText ??= $this->textOf($this->back);
        $pairs = [];
        foreach (self::SIZES as [$before, $behind]) {
            $places = [];
            foreach ($held as $path) {
                $places[$this->heldText->around($path, $before, $behind)][] = $path;
            }
            $places = array_map(array_reverse(...), $places);
            foreach ($back as $at => $path) {
                $beside = $this->backText->around($path, $before, $behind);
                if (($places[$beside] ?? []) !== []) {
                    $pairs[array_pop($places[$beside])] = $path;
                    unset($back[$at]);
                }
            }
            if ($back === []) {
                return $pairs;
            }
            $held = array_filter($held, static fn (string $path): bool => !isset($pairs[$path]));
        }

        return $pairs + array_combine(array_slice($held, 0, count($back)), $back);
    }

    private function textOf(WrittenLeaf $leaf): LeafText
    {
        $text = new LeafText();
        foreach ($leaf->lists as $path => $nodes) {
            $this->addNodes($nodes, $path, $text);
        }

        return $text;
    }

    /**
     * @param array<\MarkupCarve\Carve\Ast\Node> $nodes
     * @param string $path
     * @param \MarkupCarve\Carve\Writer\LeafText $text
     */
    private function addNodes(array $nodes, string $path, LeafText $text): void
    {
        foreach ($nodes as $index => $node) {
            $this->addNode($node, $path . '/' . $index, $text);
        }
    }

    private function addNode(Node $node, string $path, LeafText $text): void
    {
        if ($node instanceof Text) {
            $text->add($node->value);

            return;
        }
        $start = $text->length();
        $text->add($node instanceof Abbreviation ? $node->key : $this->read->value($node));
        foreach ($this->read->walkedValues($node) as $field => $value) {
            if ($value instanceof Node) {
                $this->addNode($value, $path . '/' . $field, $text);
            } elseif (is_array($value)) {
                /** @var array<\MarkupCarve\Carve\Ast\Node> $nodes */
                $nodes = $value;
                $this->addNodes($nodes, $path . '/' . $field, $text);
            }
        }
        $text->place($path, $start);
    }
}
