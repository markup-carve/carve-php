<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Abbreviation;
use MarkupCarve\Carve\Ast\Node\Text;

/**
 * The text of a leaf without its blanks, with the place of each node in it.
 *
 * @internal
 */
final class LeafText
{
    private string $text = '';

    /**
     * @var array<string, array{int, int}> Where each node starts and ends, by its path.
     */
    private array $places = [];

    private readonly NodeRead $read;

    public function __construct(WrittenLeaf $leaf)
    {
        $this->read = new NodeRead();
        foreach ($leaf->lists as $path => $nodes) {
            $this->addNodes($nodes, $path);
        }
    }

    /**
     * The last `$before` bytes in front of the node at `$path` and the first `$behind` ones after it.
     */
    public function around(string $path, int $before, int $behind): string
    {
        [$start, $end] = $this->places[$path] ?? [0, 0];
        $from = max(0, $start - $before);

        return substr($this->text, $from, $start - $from) . "\0" . substr($this->text, $end, $behind);
    }

    /**
     * @param array<\MarkupCarve\Carve\Ast\Node> $nodes
     * @param string $path
     */
    private function addNodes(array $nodes, string $path): void
    {
        foreach ($nodes as $index => $node) {
            $this->addNode($node, $path . '/' . $index);
        }
    }

    private function addNode(Node $node, string $path): void
    {
        if ($node instanceof Text) {
            $this->addText($node->value);

            return;
        }
        $start = strlen($this->text);
        $this->addText($node instanceof Abbreviation ? $node->key : $this->read->value($node));
        foreach ($this->read->walkedValues($node) as $field => $value) {
            if ($value instanceof Node) {
                $this->addNode($value, $path . '/' . $field);
            } elseif (is_array($value)) {
                /** @var array<\MarkupCarve\Carve\Ast\Node> $nodes */
                $nodes = $value;
                $this->addNodes($nodes, $path . '/' . $field);
            }
        }
        $this->places[$path] = [$start, strlen($this->text)];
    }

    private function addText(string $value): void
    {
        $this->text .= str_replace([' ', "\t", "\r", "\n"], '', $value);
    }
}
