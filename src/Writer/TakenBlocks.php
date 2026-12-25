<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\NodeType;

/**
 * C2-W-117, C2-W-124: the blocks that a verbatim span over a blank line takes in, as a fence in it does. The write
 * without the spans tells where each block stands, since its source has the same lines but those of the spans.
 *
 * @internal
 */
final class TakenBlocks
{
    /**
     * The paths of the blocks that hold no block and read back as they do without the spans.
     *
     * @var array<string, true>
     */
    private array $held = [];

    /**
     * The paths of the nodes above them.
     *
     * @var array<string, true>
     */
    private array $above = [];

    /**
     * The highest nodes of which no block reads back, by path.
     *
     * @var array<string, \MarkupCarve\Carve\Ast\Node>
     */
    private array $taken = [];

    /**
     * The blocks of the source by type and first line. No two blocks of one type that hold no block start on one line.
     *
     * @var array<string, \MarkupCarve\Carve\Ast\Node>
     */
    private array $blocks = [];

    /**
     * The lines that the spans before the current block add.
     */
    private int $added = 0;

    private readonly ReadbackPrint $prints;

    /**
     * @param \MarkupCarve\Carve\Writer\NodeRead $read
     * @param array<string, int> $lines The lines that the spans add to each node above one of them, by path.
     * @param array<string, true> $lost The paths of the nodes that the write without the spans loses.
     */
    public function __construct(
        private readonly NodeRead $read,
        private readonly array $lines,
        private readonly array $lost,
    ) {
        $this->prints = new ReadbackPrint(new ReadonlyInput(kinds: true, readBack: true, nodeIds: false));
    }

    /**
     * The lines that `$spans` add to each node above one of them, by path.
     *
     * @param array<string, int> $spans The lines that each adds, by path.
     *
     * @return array<string, int>
     */
    public static function addedLines(array $spans): array
    {
        $lines = ['' => 0];
        foreach ($spans as $path => $added) {
            while ($path !== '') {
                $path = substr($path, 0, (int)strrpos($path, '/'));
                $lines[$path] = ($lines[$path] ?? 0) + $added;
            }
        }

        return $lines;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node\Document $tree
     * @param \MarkupCarve\Carve\Ast\Node\Document $source The read-back of its source.
     * @param \MarkupCarve\Carve\Ast\Node\Document $control The read-back of the source without the spans.
     */
    public function compare(Document $tree, Document $source, Document $control): void
    {
        $this->collect($source);
        $this->visit($tree, $control, '');
    }

    /**
     * Whether `$path` is that of a block that reads back, or of a node above or in one.
     */
    public function isHeld(string $path): bool
    {
        if (isset($this->above[$path])) {
            return true;
        }
        for (; $path !== ''; $path = substr($path, 0, (int)strrpos($path, '/'))) {
            if (isset($this->held[$path])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether `$path` is that of a node that is taken in, or of one in it.
     */
    public function isTaken(string $path): bool
    {
        for (; $path !== ''; $path = substr($path, 0, (int)strrpos($path, '/'))) {
            if (isset($this->taken[$path])) {
                return true;
            }
        }

        return false;
    }

    /**
     * The highest nodes of which no block reads back, by path.
     *
     * @return array<string, \MarkupCarve\Carve\Ast\Node>
     */
    public function taken(): array
    {
        return $this->taken;
    }

    private function collect(Node $node): void
    {
        $children = $this->childBlocks($node);
        $line = $this->read->pos($node)?->startLine;
        if ($children === [] && $line !== null) {
            $this->blocks[$node->type()->value . ' ' . $line] = $node;
        }
        foreach ($children as $child) {
            $this->collect($child);
        }
    }

    /**
     * Whether no block of `$node`, which reads back as `$read` without the spans, reads back.
     */
    private function visit(Node $node, ?Node $read, string $path): bool
    {
        $children = $this->childBlocks($node);
        if ($children === []) {
            return $this->visitBlock($node, $read, $path);
        }
        $parts = $this->parts($children, $read, $path);
        $before = $this->added;
        $gone = [];
        $held = false;
        foreach ($children as $at => $child) {
            $step = $path . '/children/' . $at;
            if ($this->visit($child, $parts[$at] ?? null, $step)) {
                $gone[$step] = $child;
            }
            $held = $held || isset($this->held[$step]) || isset($this->above[$step]);
        }
        // The caption of a block stands behind its children.
        $this->added = $before + ($this->lines[$path] ?? 0);
        if (count($gone) === count($children)) {
            return true;
        }
        if ($held) {
            $this->above[$path] = true;
        }
        $this->taken += $gone;

        return false;
    }

    /**
     * The nodes that `$children` read back as without the spans, where the write without them tells.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $children
     * @param \MarkupCarve\Carve\Ast\Node|null $read
     * @param string $path
     *
     * @return array<int, \MarkupCarve\Carve\Ast\Node>
     */
    private function parts(array $children, ?Node $read, string $path): array
    {
        $standing = array_filter(array_keys($children), fn (int $at): bool => !isset($this->lost[$path . '/children/' . $at]));
        $parts = $read === null ? [] : $this->childBlocks($read);
        if (count($standing) !== count($parts)) {
            return [];
        }

        return array_filter(
            array_combine($standing, $parts),
            static fn (Node $part, int $at): bool => $part::class === $children[$at]::class,
            ARRAY_FILTER_USE_BOTH,
        );
    }

    private function visitBlock(Node $node, ?Node $read, string $path): bool
    {
        $line = $read === null ? null : $this->read->pos($read)?->startLine;
        $at = $node->type()->value . ' ' . ((int)$line + $this->added);
        $this->added += $this->lines[$path] ?? 0;
        if ($read === null || $line === null || isset($this->lines[$path])) {
            return false;
        }
        $block = $this->blocks[$at] ?? null;
        if ($block === null || $this->prints->printNode($block) !== $this->prints->printNode($read)) {
            return true;
        }
        $this->held[$path] = true;

        return false;
    }

    /**
     * The children of `$node` that are blocks. A table counts as a block that holds none.
     *
     * @return array<int, \MarkupCarve\Carve\Ast\Node>
     */
    private function childBlocks(Node $node): array
    {
        $children = $node instanceof Table ? [] : $this->read->childList($node);
        foreach ($children as $child) {
            if (!in_array($child->type(), NodeType::INLINE, true)) {
                return $children;
            }
        }

        return [];
    }
}
