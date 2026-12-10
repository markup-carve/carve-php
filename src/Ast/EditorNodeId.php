<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Ast;

/**
 * The session ID of the node at `path`.
 *
 * @internal
 */
final readonly class EditorNodeId
{
    public function __construct(public string $id, public string $path)
    {
    }
}
