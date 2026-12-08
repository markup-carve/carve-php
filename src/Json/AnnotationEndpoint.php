<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Json;

use JsonSerializable;

/**
 * One end of an annotation range: the node at `path` and a UTF-8 byte `offset` into its annotation text (C2-A-207).
 */
final readonly class AnnotationEndpoint implements JsonSerializable
{
    /**
     * @throws \MarkupCarve\Carve\Json\TreeError With a path relative to the endpoint.
     */
    public function __construct(public string $path, public int $offset)
    {
        if (!(new PatchEntryReader())->isPointer($path)) {
            throw new TreeError('annotation-range-schema', '/path');
        }
        if ($offset < 0) {
            throw new TreeError('annotation-range-schema', '/offset');
        }
    }

    /**
     * @return array{path: string, offset: int}
     */
    public function jsonSerialize(): array
    {
        return ['path' => $this->path, 'offset' => $this->offset];
    }
}
