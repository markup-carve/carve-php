<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use MarkupCarve\Carve\Ast\Enum\DirectiveKind;
use MarkupCarve\Carve\Ast\Node\Directive;
use MarkupCarve\Carve\Ast\Node\IncludeNode;

/**
 * C2-H-158: the first top-level footnotes directive, which places the notes section. The blocks of an expanded include
 * stand in its place (C2-N-075).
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
            $included = $block instanceof IncludeNode && $block->children !== null ? $this->in($block->children) : null;
            if ($included !== null) {
                return $included;
            }
        }

        return null;
    }
}
