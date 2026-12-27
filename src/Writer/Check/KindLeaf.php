<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

/**
 * One immutable text or markup boundary in a reported-kind block.
 *
 * @internal
 */
final class KindLeaf
{
    public function __construct(
        public readonly ?Node $text,
        public readonly bool $lineStart,
        public readonly string $kind,
        public readonly bool $dash,
        public readonly ?string $mark,
        public readonly bool $backslash,
        public readonly bool $space = false,
        public readonly int $last = 0x21,
    ) {
    }
}
