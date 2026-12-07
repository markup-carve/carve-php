<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Ast;

use JsonSerializable;

/**
 * A node of an editor snapshot's tree: its RFC 6901 path, its byte range in the source and its syntax tokens.
 */
final readonly class EditorNode implements JsonSerializable
{
    /**
     * @param string $path
     * @param int $startByte
     * @param int $endByte
     * @param \MarkupCarve\Carve\Ast\NodeType $type
     * @param list<\MarkupCarve\Carve\Ast\EditorToken> $tokens In source order.
     */
    public function __construct(
        public string $path,
        public int $startByte,
        public int $endByte,
        public NodeType $type,
        public array $tokens = [],
    ) {
    }

    /**
     * The same node with other syntax tokens.
     *
     * @param list<\MarkupCarve\Carve\Ast\EditorToken> $tokens
     */
    public function withTokens(array $tokens): self
    {
        return new self($this->path, $this->startByte, $this->endByte, $this->type, $tokens);
    }

    /**
     * @return array{path: string, startByte: int, endByte: int, type: string, tokens: list<\MarkupCarve\Carve\Ast\EditorToken>}
     */
    public function jsonSerialize(): array
    {
        return [
            'path' => $this->path,
            'startByte' => $this->startByte,
            'endByte' => $this->endByte,
            'type' => $this->type->value,
            'tokens' => $this->tokens,
        ];
    }
}
