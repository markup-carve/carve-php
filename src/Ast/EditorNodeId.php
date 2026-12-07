<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Ast;

use JsonSerializable;

/**
 * The session ID of the node at `path`.
 */
final readonly class EditorNodeId implements JsonSerializable
{
    public function __construct(public string $id, public string $path)
    {
    }

    /**
     * @return array{id: string, path: string}
     */
    public function jsonSerialize(): array
    {
        return ['id' => $this->id, 'path' => $this->path];
    }
}
