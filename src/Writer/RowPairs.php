<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node\Document;

/**
 * The table rows of a tree beside those of its source.
 *
 * @internal
 */
final readonly class RowPairs
{
    /**
     * @var array<int, \MarkupCarve\Carve\Writer\HeldRow> The rows of the tree.
     */
    public array $held;

    /**
     * @var array<int, \MarkupCarve\Carve\Writer\HeldRow> Those of the source, none where it has more or fewer of them.
     */
    public array $after;

    public RowLayouts $layouts;

    /**
     * @param \MarkupCarve\Carve\Ast\Node\Document $tree
     * @param \MarkupCarve\Carve\Ast\Node\Document $source The read of the source.
     */
    public function __construct(public Document $tree, Document $source)
    {
        $read = new NodeRead();
        $this->held = (new HeldRows($read, $tree))->rows;
        $after = (new HeldRows($read, $source))->rows;
        $this->after = count($after) === count($this->held) ? $after : [];
        $this->layouts = new RowLayouts($read);
    }
}
