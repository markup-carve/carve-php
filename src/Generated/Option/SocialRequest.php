<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated\Option;

use MarkupCarve\Carve\Ast\Value\JsonValue;

/**
 * C2-H-126: what a social resolver is called with; `context` is the host value of the `social` option, unchanged.
 */
final readonly class SocialRequest
{
    public function __construct(
        public SocialKind $kind,
        public string $name,
        public ?JsonValue $context = null,
    ) {
    }
}
