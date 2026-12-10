<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use MarkupCarve\Carve\Ast\BlockContent;
use MarkupCarve\Carve\Ast\Generated\SnippetDefinition;
use MarkupCarve\Carve\Ast\Value\Position;
use MarkupCarve\Carve\Node;

/**
 * The top-level blocks of an engine transform's result that equal a block of the view it got, so the readonly result
 * keeps the view's node. A block the transform kept or moved is found by identity; any other is compared at its own
 * index, then against the view's blocks within a bounded number of comparisons, so a long reordered view stays linear.
 *
 * @internal Goes with EngineViewTransform.
 */
final class KeptBlocks
{
    /**
     * @var int
     */
    private const SCAN_BUDGET = 4096;

    /**
     * The index of each block the transform got, by object id.
     *
     * @var array<int, int>
     */
    private array $byId = [];

    private int $budget = self::SCAN_BUDGET;

    /**
     * The positions of the view's top-level definitions, by offsets and file.
     *
     * @var array<string, \MarkupCarve\Carve\Ast\Value\Position>|null
     */
    private ?array $definitions = null;

    /**
     * @param array<\MarkupCarve\Carve\Node> $originals The engine blocks the transform got.
     * @param array<\MarkupCarve\Carve\Node> $before Copies of them, untouched by the transform.
     * @param array<\MarkupCarve\Carve\Ast\BlockContent> $viewChildren The readonly blocks they were read from.
     */
    public function __construct(private readonly array $originals, private readonly array $before, private readonly array $viewChildren)
    {
        foreach ($originals as $at => $node) {
            $this->byId[spl_object_id($node)] = $at;
        }
    }

    /**
     * @param array<\MarkupCarve\Carve\Node> $changed The transform's top-level blocks.
     * @param array<int, \MarkupCarve\Carve\Ast\BlockContent> $read Their readonly form.
     *
     * @return array<int, \MarkupCarve\Carve\Ast\BlockContent>
     */
    public function in(array $changed, array $read): array
    {
        if (count($this->before) !== count($this->viewChildren) || count($this->originals) !== count($this->before)) {
            return $read;
        }
        foreach ($changed as $i => $child) {
            $at = $this->equalAt($child, $i);
            if ($at !== null && isset($this->viewChildren[$at])) {
                $read[$i] = $this->viewChildren[$at];
            } elseif (isset($read[$i])) {
                $read[$i] = $this->edited($read[$i]);
            }
        }

        return $read;
    }

    /**
     * C2-N-095: a definition the transform edited in place or cloned stays the authored one, as the engine node keeps
     * its mark; the readonly one takes the view definition's position, by which a `with...()` copy is known.
     */
    private function edited(BlockContent $read): BlockContent
    {
        if (!$read instanceof SnippetDefinition || $read->pos === null) {
            return $read;
        }
        if ($this->definitions === null) {
            $this->definitions = [];
            foreach ($this->viewChildren as $view) {
                if ($view instanceof SnippetDefinition && $view->pos !== null) {
                    $this->definitions[$this->key($view->pos)] ??= $view->pos;
                }
            }
        }
        $pos = $this->definitions[$this->key($read->pos)] ?? null;

        return $pos !== null && $pos == $read->pos ? $read->withPos($pos) : $read;
    }

    private function key(Position $pos): string
    {
        return $pos->startOffset . ':' . $pos->endOffset . ':' . ($pos->file ?? '');
    }

    private function equalAt(Node $child, int $i): ?int
    {
        $at = $this->byId[spl_object_id($child)] ?? null;
        if ($at !== null && Extensions::same($child, $this->before[$at])) {
            return $at;
        }
        if (isset($this->before[$i]) && Extensions::same($child, $this->before[$i])) {
            return $i;
        }

        return $this->scanned($child, $i);
    }

    private function scanned(Node $child, int $i): ?int
    {
        foreach ($this->before as $at => $node) {
            if ($this->budget <= 0) {
                return null;
            }
            $this->budget--;
            if ($at !== $i && Extensions::same($child, $node)) {
                return $at;
            }
        }

        return null;
    }
}
