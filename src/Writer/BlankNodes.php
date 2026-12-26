<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\NodeType;

/**
 * Whether the writer writes nothing for the inline nodes of a slot but blanks.
 *
 * @internal
 */
final readonly class BlankNodes
{
    public function __construct(private NodeRead $read)
    {
    }

    /**
     * Whether the writer writes nothing for `$nodes` but blanks.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     */
    public function areBlank(array $nodes): bool
    {
        foreach ($nodes as $node) {
            if (!$this->isBlank($node)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     */
    public function isBlank(Node $node): bool
    {
        $type = $this->read->kind($node);
        if ($type === NodeType::Text || $type === NodeType::SoftBreak) {
            return !$this->read->has($node, 'attrs') && trim($this->read->str($node, 'value'), " \t\r\n") === '';
        }
        if ($type === NodeType::SmallCaps) {
            return $this->areBlank($this->read->childList($node));
        }
        if ($node instanceof InlineExtension) {
            return !$this->read->spellsExtension($node) && $this->areBlank($this->read->writtenFallback($node));
        }

        return $this->read->isOmittedPair($node);
    }
}
