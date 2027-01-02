<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Cli;

/**
 * What a fix of `fence-title-syntax` moves: where its code block starts, the attributes the block gets, and the other text
 * of the edit, which writes them with or without a blank line above.
 *
 * @internal
 */
final readonly class FenceMove
{
    /**
     * @param int $block
     * @param list<string> $parts
     * @param string|null $other
     */
    public function __construct(public int $block, public array $parts, public ?string $other = null)
    {
    }
}
