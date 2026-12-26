<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed\Diff;

use MarkupCarve\Carve\Ast\Node;

/**
 * C2-H-221: the alignment of inline nodes. Under a profile adjacent texts read as one, so lists with the same text are
 * the same, and between two equal nodes the texts are joined before they pair.
 *
 * @internal
 */
final readonly class DiffInlineAlignment
{
    private JoinedTexts $texts;

    /**
     * @param \MarkupCarve\Carve\Html\Typed\Diff\DiffAlignment<\MarkupCarve\Carve\Ast\Node> $nodes
     * @param bool $joins Whether a profile other than `full` wrote some of the texts.
     */
    public function __construct(private DiffAlignment $nodes, private bool $joins)
    {
        $this->texts = new JoinedTexts();
    }

    /**
     * @param list<\MarkupCarve\Carve\Ast\Node> $a
     * @param list<\MarkupCarve\Carve\Ast\Node> $b
     *
     * @return list<\MarkupCarve\Carve\Html\Typed\Diff\DiffStep>
     */
    public function align(array $a, array $b): array
    {
        $steps = $this->nodes->align($a, $b);
        if (!$this->joins || $this->same($steps) || (!$this->texts->hasJoints($a) && !$this->texts->hasJoints($b))) {
            return $steps;
        }
        $joined = $this->nodes->align($this->texts->of($a), $this->texts->of($b));
        if ($this->same($joined)) {
            return $joined;
        }
        $out = [];
        $removed = [];
        $added = [];
        $gap = [];
        foreach ($steps as $step) {
            if ($step->kind === DiffStepKind::Same) {
                array_push($out, ...$this->gap($gap, $removed, $added));
                $out[] = $step;
                $removed = $added = $gap = [];

                continue;
            }
            $gap[] = $step;
            if ($step->old instanceof Node) {
                $removed[] = $step->old;
            }
            if ($step->next instanceof Node) {
                $added[] = $step->next;
            }
        }
        array_push($out, ...$this->gap($gap, $removed, $added));

        return $out;
    }

    /**
     * @param list<\MarkupCarve\Carve\Html\Typed\Diff\DiffStep> $steps
     * @param list<\MarkupCarve\Carve\Ast\Node> $removed
     * @param list<\MarkupCarve\Carve\Ast\Node> $added
     *
     * @return list<\MarkupCarve\Carve\Html\Typed\Diff\DiffStep>
     */
    private function gap(array $steps, array $removed, array $added): array
    {
        return $this->texts->hasJoints($removed) || $this->texts->hasJoints($added)
            ? $this->nodes->align($this->texts->of($removed), $this->texts->of($added)) : $steps;
    }

    /**
     * @param list<\MarkupCarve\Carve\Html\Typed\Diff\DiffStep> $steps
     */
    private function same(array $steps): bool
    {
        foreach ($steps as $step) {
            if ($step->kind !== DiffStepKind::Same) {
                return false;
            }
        }

        return true;
    }
}
