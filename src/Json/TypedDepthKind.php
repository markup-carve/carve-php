<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Json;

/**
 * How one node kind counts in the depth test of `TreeReader::checkTree()`, and the fields that hold its child slots.
 *
 * @internal
 */
final readonly class TypedDepthKind
{
    /**
     * @param bool $inline The kind counts inline levels; any other kind resets them.
     * @param int $step The levels the kind adds.
     * @param bool $include Its children start again at block level 0 (C2-A-171).
     * @param array<string> $fields
     */
    public function __construct(
        public bool $inline,
        public int $step,
        public bool $include,
        public array $fields,
    ) {
    }
}
