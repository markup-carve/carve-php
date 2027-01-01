<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Paragraph;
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

            $result = new WriteResult($written->source, EntryOrder::sort($tree, $flat->losses($written->diagnostics)));
            $keepsTexts = $written->diagnostics === [] && !(new LostCellBlocks($this->nodeRead))->takeBlanks($tree, $result);
            $this->flattened = $keepsTexts ? $result : null;

            return $result;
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

    /**
     * C2-W-117: the attribute line of a paragraph with nothing but lost soft breaks stands above no content.
     */
    private function withOrphanedAttributeLines(WriteResult $written, Node $tree): WriteResult
    {
        $lead = new LeadBreaks($this->nodeRead);
        $losses = new State([], false, false);
        $seen = [];
        foreach ($written->diagnostics as $entry) {
            $lost = $entry->code->value === 'structure-unspellable' ? '~/children/\d+$~' : '~/(?:attrs|lang)$~';
            $path = preg_replace($lost, '', (string)$entry->path) ?? '';
            if ($path === $entry->path || isset($seen[$path])) {
                continue;
            }
            $seen[$path] = true;
            $paragraph = $this->nodeAt($tree, $path);
            foreach ($paragraph instanceof Paragraph ? $lead->orphanedFields($paragraph) : [] as $field) {
                $losses->lose($path, Kinds::name($paragraph), $field);
            }
        }

        return $losses->losses === [] ? $written
            : new WriteResult($written->source, [...$written->diagnostics, ...$losses->losses]);
    }
}
