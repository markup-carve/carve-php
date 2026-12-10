<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Generated\Text;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Diagnostics\Message;
use MarkupCarve\Carve\Export\Typed\TypedMarkdownSnippets;
use MarkupCarve\Carve\Export\Typed\TypedSnippetRefusal;
use MarkupCarve\Carve\Html\RenderLoss;
use MarkupCarve\Carve\Snippet\Expander;
use WeakMap;

/**
 * A changed view of snippet copies, as the engine renders it: the uses the expansion refused are reported before the
 * render's own losses (C2-N-093), and a loss is located in the tree before the expansion, a copied node at the
 * authored node it stands for (C2-N-092).
 *
 * @internal
 */
final class TypedViewCopies
{
    /**
     * The authored node of `$tree` each node of the view stands for.
     *
     * @var \WeakMap<\MarkupCarve\Carve\Ast\Node, \MarkupCarve\Carve\Ast\Node>
     */
    private WeakMap $authored;

    /**
     * The position of each node of the expanded view in its walk.
     *
     * @var array<int, int>
     */
    private array $index = [];

    /**
     * The nodes of the view in the order of that walk, or null where the view is the expanded tree itself.
     *
     * @var array<int, object>|null
     */
    private ?array $nodes = null;

    public function __construct(private readonly Document $tree)
    {
        $this->authored = new WeakMap();
    }

    /**
     * The losses of the uses the expansion of `$expanded` refused, each on the node that stands for it in `$view` (the
     * same tree or its decoded copy). Null where the engine's expansion carries a budget this render does not (C2-N-094)
     * or a node cannot be placed.
     *
     * @return array<\MarkupCarve\Carve\Html\RenderLoss>|null
     */
    public function losses(TypedMarkdownSnippets $expansion, Document $expanded, Document $view): ?array
    {
        if (!$expansion->withinHalfBudgets()) {
            return null;
        }
        $this->map($expansion, $expanded, $view);
        $losses = [];
        foreach ($expansion->refusals as $refusal) {
            $loss = $this->loss($refusal);
            if ($loss === null) {
                return null;
            }
            $losses[] = $loss;
        }

        return $losses;
    }

    /**
     * The render losses as diagnostics, located as the engine locates the losses of a view of copies.
     *
     * @param \MarkupCarve\Carve\Html\Typed\TypedRenderLosses $losses
     * @param \MarkupCarve\Carve\Ast\Generated\Document $doc
     * @param array<\MarkupCarve\Carve\Html\RenderLoss> $counted
     * @param string|null $source
     *
     * @return array<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    public function located(TypedRenderLosses $losses, Document $doc, array $counted, ?string $source): array
    {
        $authored = $this->authored;
        $mapped = array_values(array_map(static function (RenderLoss $loss) use ($authored): RenderLoss {
            $node = $loss->at === null ? null : $authored[$loss->at] ?? null;

            return $node === null ? $loss : $loss->locatedAt($node);
        }, $counted));

        return $losses->diagnostics($doc, $mapped, $source, $this->tree);
    }

    private function map(TypedMarkdownSnippets $expansion, Document $expanded, Document $view): void
    {
        $at = 0;
        foreach ((new NodeWalker($expanded))->walk() as $node) {
            $this->index[spl_object_id($node)] = $at++;
        }
        $this->nodes = $expanded === $view ? null : iterator_to_array((new NodeWalker($view))->walk(), false);
        $inTree = new WeakMap();
        foreach ((new NodeWalker($this->tree))->walk() as $node) {
            $inTree[$node] = true;
        }
        $standIns = $expansion->standIns();
        foreach ((new NodeWalker($expanded))->walk() as $node) {
            $authored = $standIns->of($node);
            $placed = $this->placed($node);
            if ($authored instanceof Node && $placed instanceof Node && $authored !== $placed && isset($inTree[$authored])) {
                $this->authored[$placed] = $authored;
            }
        }
    }

    /**
     * The node of the view that stands for `$node` of the expanded view.
     */
    private function placed(object $node): ?object
    {
        $at = $this->index[spl_object_id($node)] ?? null;

        return $this->nodes === null || $at === null ? ($at === null ? null : $node) : $this->nodes[$at] ?? null;
    }

    private function loss(TypedSnippetRefusal $refusal): ?RenderLoss
    {
        if ($refusal->code === 'snippet-budget') {
            return null;
        }
        // A use refused inside a copy is reported at the authored use's range, with no path.
        $node = $refusal->authored !== null ? new Text('', pos: $refusal->authored->pos) : $this->placed($refusal->placed);
        if (!$node instanceof Node || $refusal->authored === null && $node::class !== $refusal->placed::class) {
            return null;
        }
        $slots = ['name' => $refusal->use->name, 'limit' => Expander::DEPTH];

        return new RenderLoss(
            $refusal->code,
            'warning',
            Message::fill($refusal->code, $slots),
            $refusal->use->pos?->file,
            null,
            $slots,
            null,
            $node,
        );
    }
}
