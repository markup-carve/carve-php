<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Layout\Layout;

/**
 * The writes of a tree whose captions, cells or paragraphs hold what no source can hold there, from a tree without it.
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 *
 * @internal
 */
trait WriteRespelledSlots
{
    /**
     * @param \MarkupCarve\Carve\Ast\Node\Document $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, DecodedValue> $options
     * @param bool $readsSupplied
     *
     * @return \MarkupCarve\Carve\Writer\WriteResult|null Null where the tree is written as it is.
     */
    private function writeRespelled(Document $tree, ?Layout $layout, array $options, bool $readsSupplied): ?WriteResult
    {
        $leadBreaks = false;
        $flat = FlatSlots::of($this->nodeRead, $tree, $leadBreaks, $layout, $this->text);
        if ($flat !== null) {
            $flatTree = $this->nodeRead->withChildren($tree, $flat->children);
            $written = $this->writeWithDiagnostics($flatTree, $flat->layout($layout), $options, $readsSupplied);

            return new WriteResult($written->source, EntryOrder::sort($tree, $flat->losses($written->diagnostics)));
        }
        $feeds = $this->feedsCellLine ? new CellLineFeeds($this->nodeRead, $this->tableFormats($layout, $options)) : null;
        $oneLine = $feeds?->without($tree);
        if ($feeds !== null && $oneLine !== null) {
            $this->text->addLineBlanks($feeds->blanks);
            $written = $this->writeWithDiagnostics($oneLine, $layout, $options, $readsSupplied);

            return new WriteResult($written->source, EntryOrder::sort($tree, $feeds->losses($written->diagnostics)));
        }
        $lead = $leadBreaks ? new LeadBreaks($this->nodeRead) : null;
        $leadChildren = $lead?->children($tree);
        if ($lead === null || $leadChildren === null) {
            return null;
        }
        $leadTree = $this->nodeRead->withChildren($tree, $leadChildren);
        $written = $this->writeWithDiagnostics($leadTree, $lead->layout($layout), $options, $readsSupplied);

        return new WriteResult($written->source, EntryOrder::sort($tree, $lead->losses($written->diagnostics)));
    }
}
