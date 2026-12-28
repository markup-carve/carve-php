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
     * @var array<string, array{int, int, int}> Where each node starts and ends and how many blanks it holds, by its path.
     */
    private array $places = [];

    private int $blanks = 0;

    /**
     * @var array<string, array<string, array<\MarkupCarve\Carve\Ast\Node>>>
     */
    private readonly array $cited;

    private readonly NodeRead $read;

    /**
     * @param \MarkupCarve\Carve\Writer\WrittenLeaf $leaf
     * @param array<string, array{string, int}> $texts What stands for the content of a node, as `in()` gives it, by path.
     */
    public function __construct(WrittenLeaf $leaf, private readonly array $texts = [])
    {
        $this->read = new NodeRead();
        $this->cited = $leaf->cited;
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
     * The text of what stands in the node at `$path`, and how many blanks it holds.
     *
     * @return array{string, int}
     */
    public function in(string $path): array
    {
        [$start, $end, $blanks] = $this->places[$path] ?? [0, 0, 0];

        return [substr($this->text, $start, $end - $start), $blanks];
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
        $blanks = $this->blanks;
        if (isset($this->texts[$path])) {
            [$text, $count] = $this->texts[$path];
            $this->text .= $text;
            $this->blanks += $count;
            $this->places[$path] = [$start, strlen($this->text), $count];

            return;
        }
        foreach ($this->cited[$path] ?? [] as $at => $nodes) {
            $this->addNodes($nodes, $at);
        }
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
        $this->places[$path] = [$start, strlen($this->text), $this->blanks - $blanks];
    }

    private function addText(string $value): void
    {
        $this->text .= str_replace([' ', "\t", "\r", "\n"], '', $value, $count);
        $this->blanks += $count;
    }
}
