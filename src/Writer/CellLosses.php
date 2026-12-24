<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use Closure;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\HardBreak;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\Ruby;
use MarkupCarve\Carve\Ast\Node\SmallCaps;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Generated\WriterPositions as Position;

/**
 * C2-W-067, C2-W-117: the breaks and line feeds of a pipe table cell that have no spelling.
 *
 * @internal
 */
final class CellLosses
{
    public bool $hasSoftBreak = false;

    /**
     * The kinds of the lost breaks by path.
     *
     * @var array<string, string>
     */
    public array $breaks = [];

    /**
     * The paths of the texts with a line feed.
     *
     * @var list<string>
     */
    public array $texts = [];

    /**
     * @param \MarkupCarve\Carve\Writer\NodeRead $read
     * @param \Closure(string): bool $isLost Whether the node at a path is reported as lost.
     */
    public function __construct(private readonly NodeRead $read, private readonly Closure $isLost)
    {
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param string $path
     * @param bool $held Whether the nodes stand in a form that no row crosses.
     */
    public function find(array $nodes, string $path, bool $held): void
    {
        foreach ($nodes as $at => $node) {
            $here = $path . '/' . $at;
            if ($node instanceof Text) {
                if (str_contains($node->value, "\n")) {
                    $this->texts[] = $here;
                }
            } elseif ($node instanceof SoftBreak || $node instanceof HardBreak) {
                $this->hasSoftBreak = $this->hasSoftBreak || $node instanceof SoftBreak;
                if ($held || $node instanceof SoftBreak) {
                    $this->breaks[$here] = Kinds::name($node);
                }
            } else {
                $this->below($node, $here, $held);
            }
        }
    }

    private function below(Node $node, string $path, bool $held): void
    {
        if ($node instanceof Ruby) {
            foreach ($this->read->nodes($node, 'pairs') ?? [] as $at => $pair) {
                $this->find($this->read->nodes($pair, 'base') ?? [], $path . '/pairs/' . $at . '/base', $held);
                $this->find($this->read->nodes($pair, 'annotation') ?? [], $path . '/pairs/' . $at . '/annotation', true);
            }

            return;
        }
        if ($node instanceof InlineExtension && str_contains($node->name, Position::QUALIFIED_NAME_SEPARATOR)) {
            // Its source is written in place of its content, and its fallback where the source is lost.
            if (($this->isLost)($path)) {
                $this->find($this->read->nodes($node, 'fallback') ?? [], $path . '/fallback', $held);
            }

            return;
        }
        $this->find($this->read->childList($node), $path . '/children', $held || !$node instanceof SmallCaps);
    }
}
