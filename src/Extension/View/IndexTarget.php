<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension\View;

use MarkupCarve\Carve\Ast\Node\LinkReferenceDefinition;

/**
 * What a link, an image or a cross-reference of an index entry resolves to: its destination, null for an unresolved one,
 * and what a definition gives it. Where it is not certain, the render may also leave the reference unresolved: the
 * costlier form counts.
 *
 * @internal
 */
final readonly class IndexTarget
{
    public function __construct(
        public ?string $url,
        public ?string $tooltip = null,
        public ?LinkReferenceDefinition $definition = null,
        public bool $certain = true,
    ) {
    }
}
