<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed\Diff;

use Closure;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Directive;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Html\Typed\FootnotesPlace;

/**
 * The footnote sections of a diff, each at the directive that places it (C2-H-158) or behind the blocks.
 *
 * @internal
 */
final readonly class DiffNotes
{
    private ?Directive $oldPlace;

    private ?Directive $nextPlace;

    /**
     * @param \MarkupCarve\Carve\Html\Typed\Diff\TypedDiffRenderer $diff
     * @param \MarkupCarve\Carve\Html\Typed\Diff\DiffMarkup $markup
     * @param string $live The old section with the after options and title ids.
     * @param \Closure(): string $before The old section, inert.
     * @param string $after
     * @param \MarkupCarve\Carve\Ast\Node\Document $old
     * @param \MarkupCarve\Carve\Ast\Node\Document $next
     */
    public function __construct(
        private TypedDiffRenderer $diff,
        private DiffMarkup $markup,
        private string $live,
        private Closure $before,
        private string $after,
        Document $old,
        Document $next,
    ) {
        $this->oldPlace = $live === '' ? null : (new FootnotesPlace())->in($old->children);
        $this->nextPlace = $after === '' ? null : (new FootnotesPlace())->in($next->children);
    }

    /**
     * The directives of a step that place a section, each as its blocks and the section; null where neither places one.
     */
    public function at(DiffStep $step): ?string
    {
        $old = $step->old === $this->oldPlace ? $this->oldPlace : null;
        $next = $step->next === $this->nextPlace ? $this->nextPlace : null;
        if ($old === null && $next === null) {
            return null;
        }
        if ($old !== null && $next !== null) {
            return $this->lines($this->diff->blockSteps($old->children, $next->children, true), $this->both());
        }
        $before = $old !== null ? $this->lines($this->diff->placedBlocks($old->children, true), ($this->before)())
            : ($step->old instanceof Node ? $this->diff->fragment($step->old, true) : '');
        $after = $next !== null ? $this->lines($this->diff->placedBlocks($next->children, false), $this->after)
            : ($step->next instanceof Node ? $this->diff->fragment($step->next) : '');

        return $this->markup->replaced($before, $after);
    }

    private function lines(string $blocks, string $section): string
    {
        return $blocks . ($blocks === '' ? '' : "\n") . $section;
    }

    /**
     * The sections that no directive places.
     */
    public function behind(): string
    {
        if ($this->oldPlace === null && $this->nextPlace === null) {
            return $this->both();
        }

        return $this->markup->replaced(
            $this->oldPlace === null ? ($this->before)() : '',
            $this->nextPlace === null ? $this->after : '',
        );
    }

    /**
     * C2-H-219: an annotation of the render, such as a source line, makes no change.
     */
    private function both(): string
    {
        return $this->markup->unannotated($this->live) === $this->markup->unannotated($this->after)
            ? $this->after : $this->markup->replaced(($this->before)(), $this->after);
    }
}
