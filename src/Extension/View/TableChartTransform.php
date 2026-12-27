<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension\View;

use MarkupCarve\Carve\Ast\BlockContent;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\FigureGroup;
use MarkupCarve\Carve\Ast\Node\SnippetDefinition;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\Value\NodeSlots;
use MarkupCarve\Carve\Extension\TableChart;
use WeakMap;

/**
 * `TableChart::bundle()`: each table with the attribute `chart` becomes `carve.tableChart` (C2-X-091).
 *
 * @internal
 */
final readonly class TableChartTransform implements BuildsFallbacks
{
    private ViewEdit $edit;

    public function __construct(private CoreFallback $fallback = new CoreFallback())
    {
        $this->edit = new ViewEdit();
    }

    public function withFallback(CoreFallback $fallback): self
    {
        return new self($fallback);
    }

    public function transform(Document $view): Document
    {
        /** @var \WeakMap<\MarkupCarve\Carve\Ast\Node\Table, true> $panels */
        $panels = new WeakMap();
        $drawn = ViewRewrite::document($view, fn (Node $node): Node|false|null => $this->replaced($node, $panels), false, false);

        return $drawn === $view ? $view : $this->edit->declared($drawn, TableChart::NAME, ['table']);
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param \WeakMap<\MarkupCarve\Carve\Ast\Node\Table, true> $panels The direct children of the figure groups met so far.
     *
     * @return \MarkupCarve\Carve\Ast\Node|false|null
     */
    private function replaced(Node $node, WeakMap $panels): Node|false|null
    {
        // C2-N-090: a definition renders nothing, so its tables count where a use copies them.
        if ($node instanceof SnippetDefinition) {
            return false;
        }
        foreach ($node instanceof FigureGroup ? $node->children : [] as $panel) {
            if ($panel instanceof Table) {
                $panels[$panel] = true;
            }
        }
        if (!$node instanceof Table || isset($panels[$node]) || $this->edit->pairOf($node, 'chart') === null) {
            return null;
        }

        return new BlockExtension(
            [],
            TableChart::NAME,
            $this->fallback->of($this->edit->copies([$node]), BlockContent::class),
            '1',
            slots: new NodeSlots(['table' => [$node]]),
            pos: $node->pos,
        );
    }
}
