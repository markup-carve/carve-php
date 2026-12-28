<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use MarkupCarve\Carve\Ast\Node;

/**
 * A claim whose transform failed or gave no valid extension node: the core node stays, and the parse reports it
 * (C2-X-050).
 *
 * @internal
 */
final readonly class RefusedClaim
{
    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $name The extension.
     * @param string|null $failure Why the transform failed, or null for an invalid result.
     */
    public function __construct(public Node $node, public string $name, public ?string $failure = null)
    {
    }

    public static function message(string $name, ?string $failure): string
    {
        return ($failure === null ? 'Invalid transform of ' . $name : 'The extension ' . $name . ' transform failed: ' . $failure)
            . '; the core source node was retained';
    }
}
