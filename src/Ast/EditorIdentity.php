<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Ast;

use JsonSerializable;

/**
 * The node identity sidecar of an editor snapshot, version 1: session IDs follow uniquely matched nodes across edits.
 */
final readonly class EditorIdentity implements JsonSerializable
{
    /**
     * @var int
     */
    public const VERSION = 1;

    /**
     * @param string $session
     * @param list<\MarkupCarve\Carve\Ast\EditorNodeId> $nodes In the order of the snapshot's nodes.
     */
    public function __construct(
        public string $session,
        public array $nodes,
    ) {
    }

    /**
     * The session ID of each path.
     *
     * @return array<string, string>
     */
    public function idsByPath(): array
    {
        $ids = [];
        foreach ($this->nodes as $node) {
            $ids[$node->path] = $node->id;
        }

        return $ids;
    }

    /**
     * @return array{version: int, session: string, nodes: list<\MarkupCarve\Carve\Ast\EditorNodeId>}
     */
    public function jsonSerialize(): array
    {
        return ['version' => self::VERSION, 'session' => $this->session, 'nodes' => $this->nodes];
    }
}
