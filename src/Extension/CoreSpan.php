<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\Span;
use MarkupCarve\Carve\Ast\Value\Attributes;

/**
 * The span the renderer writes for an unqualified inline extension (C2-A-124), its attributes included.
 *
 * @internal
 */
final class CoreSpan
{
    public function of(InlineExtension $node): Span
    {
        $classes = ['ext-' . $node->name, ...$node->attrs->classes ?? []];

        return new Span(
            $node->children,
            $node->attrs === null ? new Attributes(classes: $classes) : $node->attrs->withClasses($classes),
            pos: $node->pos,
            dir: $node->dir,
            lang: $node->lang,
        );
    }
}
