<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use MarkupCarve\Carve\Ast\Enum\DirectiveKind;
use MarkupCarve\Carve\Ast\Node\Directive;

/**
 * C2-H-158: the first top-level footnotes directive, which places the notes section.
 *
 * @internal
 */
final readonly class FootnotesPlace
{
    /**
     * @param array<object> $blocks The blocks of a document.
     */
    public function in(array $blocks): ?Directive
    {
        foreach ($blocks as $block) {
            if ($block instanceof Directive && $block->kind === DirectiveKind::Footnotes) {
                return $block;
            }
        }

        return null;
    }
}
