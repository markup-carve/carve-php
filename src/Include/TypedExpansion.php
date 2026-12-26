<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Include;

use MarkupCarve\Carve\Diagnostics\TypedFindingOrigin;
use MarkupCarve\Carve\Resolve\TypedDefinitions;

/**
 * The open blocks one include directive expanded to, with the definition scope they resolve in (C2-N-053).
 *
 * @internal
 */
final class TypedExpansion
{
    /**
     * @var list<\MarkupCarve\Carve\Block\TypedFrameBuilder|\MarkupCarve\Carve\Ast\Node>
     */
    public array $children = [];

    /**
     * C2-N-020: the definitions of the file outside a selection by lines or by region. They follow the children once
     * their own includes are expanded.
     *
     * @var list<\MarkupCarve\Carve\Block\TypedFrameBuilder|\MarkupCarve\Carve\Ast\Node>
     */
    public array $outside = [];

    /**
     * Where the parse of the whole file reports, for the includes in `$outside`.
     */
    public ?TypedFindingOrigin $outsideOrigin = null;

    /**
     * A code or delimited table include: its child takes a copy of the directive's caption (C2-N-072).
     */
    public bool $copiesCaption = false;

    public function __construct(
        public readonly string $file,
        public readonly TypedDefinitions $scope,
        public readonly TypedFindingOrigin $origin,
    ) {
    }
}
