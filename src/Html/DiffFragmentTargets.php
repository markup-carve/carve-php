<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html;

use MarkupCarve\Carve\EngineOptions as Options;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Resolve\Walk;

/**
 * C2-H-219: a diff fragment holds one block of a render view, so its references keep the targets of the whole view:
 * the resolve keeps the destination the view gave them, and a cross-reference writes the view's label.
 *
 * @internal
 */
final class DiffFragmentTargets
{
    private ?RenderState $state = null;

    /**
     * The whole view's numeric results in the fragment's pre-order walk.
     *
     * @var list<array{string, int|null, int|null}>
     */
    private array $numbers = [];

    public function __construct(private readonly Node $view)
    {
    }

    /**
     * @param string $id
     * @param string $display
     * @param \MarkupCarve\Carve\EngineOptions $options The fragment's render options; the labels read no option an
     *   old-only fragment changes.
     */
    public function xrefText(string $id, string $display, Options $options): ?string
    {
        if ($this->state === null) {
            $own = clone $options;
            $own->fragmentTargets = null;
            $this->state = new RenderState($this->view, $own);
        }

        return $this->state->xrefText($id, $display);
    }

    /**
     * Save the numbers of a fragment before the local resolver clears them.
     */
    public function captureNumbers(Node $fragment): void
    {
        $this->numbers = [];
        foreach ($this->nodes($fragment) as $node) {
            $number = $node->f['number'] ?? null;
            $caption = $node->f['n'] ?? null;
            $this->numbers[] = [$node->type, is_int($number) ? $number : null, is_int($caption) ? $caption : null];
        }
    }

    /**
     * The local resolve validates the fragment and supplies its definitions. Its numbering is then replaced by the
     * whole view's numbering, which C2-H-222 assigns to every diff fragment.
     */
    public function restoreNumbers(Node $fragment): void
    {
        $nodes = $this->nodes($fragment);
        if (count($nodes) !== count($this->numbers)) {
            return;
        }
        foreach ($nodes as $at => $node) {
            if ($node->type !== $this->numbers[$at][0]) {
                return;
            }
        }
        foreach ($nodes as $at => $node) {
            [, $number, $caption] = $this->numbers[$at];
            if ($number !== null) {
                $node->f['number'] = $number;
            }
            if ($caption !== null) {
                $node->f['n'] = $caption;
            }
        }
    }

    /**
     * @return list<\MarkupCarve\Carve\Node>
     */
    private function nodes(Node $root): array
    {
        $nodes = [];
        $pending = [$root];
        while (($node = array_pop($pending)) !== null) {
            $nodes[] = $node;
            array_push($pending, ...array_reverse(Walk::allKids($node)));
        }

        return $nodes;
    }
}
