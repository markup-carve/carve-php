<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html;

use MarkupCarve\Carve\EngineOptions as Options;
use MarkupCarve\Carve\Node;

/**
 * C2-H-219: a diff fragment holds one block of a render view, so its references keep the targets of the whole view:
 * the resolve keeps the destination the view gave them, and a cross-reference writes the view's label.
 *
 * @internal
 */
final class DiffFragmentTargets
{
    private ?RenderState $state = null;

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
}
