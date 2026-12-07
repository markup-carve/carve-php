<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Include;

use MarkupCarve\Carve\Block\TypedFrameBuilder;
use MarkupCarve\Carve\Block\TypedLeafFactory;

/**
 * One block on the walk of a heading shift, with the include it was expanded from and its file's factory.
 *
 * @internal
 */
final readonly class TypedShiftEntry
{
    public function __construct(
        public TypedFrameBuilder $builder,
        public TypedExpansion $expansion,
        public ?TypedLeafFactory $leaves,
    ) {
    }
}
