<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed\Diff;

use Closure;
use MarkupCarve\Carve\Ast\Enum\DirectiveKind;
use MarkupCarve\Carve\Ast\Node\Directive;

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
     * @param \MarkupCarve\Carve\Html\Typed\Diff\DiffMarkup $markup
     * @param string $live The old section with the after options.
     * @param \Closure(): string $before The old section, inert.
     * @param string $after
     * @param list<\MarkupCarve\Carve\Ast\Node> $old The blocks of the old tree.
     * @param list<\MarkupCarve\Carve\Ast\Node> $next The blocks of the after tree.
     */
    public function __construct(
        private DiffMarkup $markup,
        private string $live,
        private Closure $before,
        private string $after,
        array $old,
        array $next,
    ) {
        $this->oldPlace = $live === '' ? null : $this->place($old);
        $this->nextPlace = $after === '' ? null : $this->place($next);
    }

    /**
     * The sections a step places, or null where it places none.
     */
    public function at(DiffStep $step): ?string
    {
        $old = $this->oldPlace !== null && $step->old === $this->oldPlace;
        $next = $this->nextPlace !== null && $step->next === $this->nextPlace;

        return match (true) {
            $old && $next => $this->both(),
            $old => $this->markup->mark(DiffStepKind::Old, ($this->before)(), true),
            $next => $this->markup->mark(DiffStepKind::New, $this->after, true),
            default => null,
        };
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

    /**
     * @param list<\MarkupCarve\Carve\Ast\Node> $blocks
     */
    private function place(array $blocks): ?Directive
    {
        foreach ($blocks as $block) {
            if ($block instanceof Directive && $block->kind === DirectiveKind::Footnotes) {
                return $block;
            }
        }

        return null;
    }
}
