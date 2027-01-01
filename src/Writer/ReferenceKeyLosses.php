<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Generated\WriterPositions as Position;

/**
 * C2-W-075: reports the keys of collapsed and shortcut references that read back as others.
 *
 * @internal
 */
final readonly class ReferenceKeyLosses
{
    public function __construct(private NodeRead $read)
    {
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     */
    public function compares(Node $node): bool
    {
        if ($node instanceof Link && in_array($this->read->string($node, 'refForm'), Position::CONTENT_KEYS, true)) {
            return true;
        }
        foreach ($this->read->childList($node) as $child) {
            if (!$child instanceof Text && $this->compares($child)) {
                return true;
            }
        }

        $caption = $this->read->node($node, 'caption');

        return $caption !== null && $this->compares($caption);
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $expected
     * @param \MarkupCarve\Carve\Ast\Node $read
     * @param array<string, bool|null> $changed What `ReadKeys` gives.
     * @param array<string, bool> $lost
     * @param \MarkupCarve\Carve\Writer\State $w
     */
    public function report(Node $expected, Node $read, array $changed, array $lost, State $w): void
    {
        foreach ($changed as $path => $hasChanged) {
            if ($hasChanged !== false && !isset($lost[$path])) {
                $w->lose(substr($path, 0, -strlen('/key')), 'link', $hasChanged === null ? null : 'key');
            }
            $lost[$path] ??= true;
        }
        $this->compare($expected, $read, '', $lost, $w);
    }

    /**
     * C2-W-075: losing an inner node does not excuse a different key on its enclosing collapsed reference.
     * The block comparison of `WriteLossAudit` skips fields below a structure loss, so compare these keys separately.
     *
     * @param \MarkupCarve\Carve\Ast\Node $expected
     * @param \MarkupCarve\Carve\Ast\Node|null $read
     * @param string $path
     * @param array<string, bool> $lost
     * @param \MarkupCarve\Carve\Writer\State $w
     */
    private function compare(Node $expected, ?Node $read, string $path, array $lost, State $w): void
    {
        if ($read === null || $this->read->kind($expected) !== $this->read->kind($read)) {
            return;
        }
        if ($this->isChanged($expected, $read) && !isset($lost[$path . '/key'])) {
            $w->lose($path, 'link', 'key');
        }
        $this->compareChildren($expected, $read, $path, $lost, $w);
        $caption = $this->read->node($expected, 'caption');
        $readCaption = $this->read->node($read, 'caption');
        if ($caption instanceof Node) {
            $this->compare(
                $caption,
                $readCaption instanceof Node ? $readCaption : null,
                $path . '/caption',
                $lost,
                $w,
            );
        }
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $expected
     * @param \MarkupCarve\Carve\Ast\Node $read
     * @param string $path
     * @param array<string, bool> $lost
     * @param \MarkupCarve\Carve\Writer\State $w
     */
    private function compareChildren(Node $expected, Node $read, string $path, array $lost, State $w): void
    {
        $readChildren = $this->read->childList($read);
        $readAt = 0;
        $previousText = false;
        foreach ($this->read->childList($expected) as $at => $child) {
            $childPath = $path . '/children/' . $at;
            if ($this->isOmitted($child, $childPath, $lost)) {
                continue;
            }
            $isText = $this->read->is($child, NodeType::Text);
            if ($isText && $previousText) {
                continue;
            }
            $actual = $readChildren[$readAt++] ?? null;
            $this->compare($child, $actual instanceof Node ? $actual : null, $path . '/children/' . $at, $lost, $w);
            $previousText = $isText;
        }
    }

    /**
     * A lost child shifts later read-back siblings. An empty text node with a lost value and a lost structure have no
     * matching read-back node, so neither consumes an index in the key comparison. Nor does a vanished block.
     *
     * @param \MarkupCarve\Carve\Ast\Node $child
     * @param string $path
     * @param array<string, bool> $lost
     */
    private function isOmitted(Node $child, string $path, array $lost): bool
    {
        return ($lost[$path] ?? false)
            || ($this->read->is($child, NodeType::Text) && $this->read->string($child, 'value') === ''
                && isset($lost[$path . '/value']))
            || (new VanishedBlocks($this->read))->has($child);
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $expected
     * @param \MarkupCarve\Carve\Ast\Node $read
     */
    private function isChanged(Node $expected, Node $read): bool
    {
        return $this->read->is($expected, NodeType::Link)
            && in_array($this->read->string($expected, 'refForm'), Position::CONTENT_KEYS, true)
            && $this->read->string($expected, 'refForm') === ($this->read->string($read, 'refForm'))
            && $this->read->string($expected, 'key') !== null
            && $this->read->string($expected, 'key') !== ($this->read->string($read, 'key'));
    }
}
