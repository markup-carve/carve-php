<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Layout\Layout;

/**
 * C2-W-088, C2-W-117: the losses and the missing escapes that another loss hides, and the writes that hide none.
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 * @internal
 */
trait WriteNamedLosses
{
    /**
     * The last write of a tree that lost nothing once the blocks of its table cells stood there as their text.
     */
    private ?WriteResult $flattened = null;

    /**
     * Whether `$written` lost only the blocks of table cells (C2-W-012). The tree with their text in place was written without a
     * loss, so its source has every escape it needs, and nothing else is lost or hidden.
     */
    public function losesOnlyBlocks(WriteResult $written): bool
    {
        return $this->flattened !== null && $this->flattened->source === $written->source
            && $this->flattened->diagnostics == $written->diagnostics;
    }

    /**
     * The write of `$tree` with the losses and the table rows that another loss hides.
     *
     * @param \MarkupCarve\Carve\Ast\Node\Document $tree
     * @param \MarkupCarve\Carve\Writer\WriteResult $written
     * @param array<string, DecodedValue> $options
     * @param bool $readsSupplied
     */
    private function withNamedLosses(Document $tree, WriteResult $written, array $options, bool $readsSupplied): WriteResult
    {
        $onlyBlocks = $this->losesOnlyBlocks($written);
        $parse = fn (string $source): Document => $this->compare->positioned($source, $options);
        $write = fn (Document $part, ?Layout $layout = null): WriteResult => $this->writeHosted($part, $layout, $options, $readsSupplied);
        $written = $onlyBlocks ? $written : (new IndependentLosses($this->nodeRead))->with($tree, $written, $write, $parse);
        $aligned = ($options['alignTables'] ?? false) === true;
        if (!$aligned && $this->fieldsOnly->covers($tree, $written)) {
            return $written;
        }
        // C2-X-023: a cell reads back with the core form of an extension source, which is no loss. One that was refused is
        // written as its fallback, which only the supplied tree holds.
        $core = $tree;
        if ((new SplicedFallbacks($this->nodeRead, $tree))->without($written->diagnostics) === null) {
            $core = $this->withCoreSources($tree, $options);
            $this->coreSources = null;
        }

        return (new TableRepair(
            $this->nodeRead,
            $write,
            $parse,
            $aligned,
            fn (Document $tables, Layout $layout): string => $this->bareSource($tables, $layout, $options, []),
        ))->with($core, $written, $onlyBlocks);
    }
}
