<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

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
     * @param array<int, \MarkupCarve\Carve\Node> $originals The engine blocks the transform got.
     * @param array<int, \MarkupCarve\Carve\Node> $before Copies of them, untouched by the transform.
     * @param array<int, \MarkupCarve\Carve\Ast\BlockContent> $viewChildren The readonly blocks they were read from.
     */
    public function __construct(private readonly array $originals, private readonly array $before, private readonly array $viewChildren)
    {
        foreach ($originals as $at => $node) {
            $this->byId[spl_object_id($node)] = $at;
        }
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Node> $changed The transform's top-level blocks.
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
            }
        }

        return $read;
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
