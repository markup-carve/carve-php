<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Ast;

use JsonSerializable;
use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Layout\Layout;
use MarkupCarve\Carve\Layout\LayoutEncoding;
use stdClass;

/**
 * One revision of an editor session: the UTF-8 source, its tree and layout record, the mapped nodes with their
 * syntax tokens and the node identity sidecar. Offsets are bytes.
 */
final readonly class EditorSnapshot implements JsonSerializable
{
    /**
     * @param string $source
     * @param int $revision 0 for the session's first source, one more for each update.
     * @param \MarkupCarve\Carve\Ast\Generated\Document $tree
     * @param \MarkupCarve\Carve\Layout\Layout $layout
     * @param list<\MarkupCarve\Carve\Ast\EditorNode> $nodes Every node of the tree, in structural walk order.
     * @param \MarkupCarve\Carve\Ast\EditorIdentity $identity
     * @param int $parsedSourceBytes The bytes this revision parsed: less than the source when it reused the previous tree.
     * @param bool $reusedPreviousTree
     * @param list<string>|null $changedPaths The paths whose session ID changed in this update; null on revision 0.
     */
    public function __construct(
        public string $source,
        public int $revision,
        public Document $tree,
        public Layout $layout,
        public array $nodes,
        public EditorIdentity $identity,
        public int $parsedSourceBytes,
        public bool $reusedPreviousTree,
        public ?array $changedPaths = null,
    ) {
    }

    /**
     * The same revision with the paths an update changed.
     *
     * @param list<string> $changedPaths
     */
    public function withChangedPaths(array $changedPaths): self
    {
        return new self(
            $this->source,
            $this->revision,
            $this->tree,
            $this->layout,
            $this->nodes,
            $this->identity,
            $this->parsedSourceBytes,
            $this->reusedPreviousTree,
            $changedPaths,
        );
    }

    /**
     * The snapshot's JSON, with the tree as its canonical JSON object.
     *
     * @return array<string, \JsonSerializable|\stdClass|list<\MarkupCarve\Carve\Ast\EditorNode>|list<string>|string|int|bool>
     */
    public function jsonSerialize(): array
    {
        $tree = json_decode(Carve::encodeTree($this->tree), false, 4096, JSON_THROW_ON_ERROR);
        $out = [
            'parsedSourceBytes' => $this->parsedSourceBytes,
            'reusedPreviousTree' => $this->reusedPreviousTree,
            'revision' => $this->revision,
            'encoding' => LayoutEncoding::Utf8->value,
            'source' => $this->source,
            'ast' => $tree instanceof stdClass ? $tree : new stdClass(),
            'layout' => $this->layout,
            'nodes' => $this->nodes,
            'identity' => $this->identity,
        ];
        if ($this->changedPaths !== null) {
            $out['changedPaths'] = $this->changedPaths;
        }

        return $out;
    }
}
