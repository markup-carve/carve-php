<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Diagnostics\DiagnosticCode;
use MarkupCarve\Carve\Json\TreeEquality;
use MarkupCarve\Carve\Writer\Check\BlankCrLines;

/**
 * @internal
 */
trait WriteLineEndLosses
{
    /**
     * A marker left without a body already has an exact loss in carriageReturnLosses().
     * Comparing the whole group there would report the enclosing list instead.
     */
    private function needsLineEndReadback(Node $tree, WriteResult $local, bool $supplied): bool
    {
        if ($local->diagnostics === [] || !str_contains($local->source, "\r\n")) {
            return false;
        }
        foreach ($local->diagnostics as $entry) {
            $path = (string)$entry->path;
            if (!str_ends_with($path, '/value')) {
                continue;
            }
            $owner = substr($path, 0, -6);
            if (
                $supplied ? $this->nodeRead->is($this->nodeAt($tree, $owner), NodeType::Table)
                : $this->emptyMarkerOwner($tree, $owner) === null
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * The comparison can stop at the first missing child. Preserve independent local losses (C2-W-117).
     * For a marker that loses its only text, carriageReturnLosses() locates the loss within the marker.
     */
    private function lineEndLosses(Node $tree, WriteResult $local, WriteResult $rounds): WriteResult
    {
        $imageWarnings = [];
        $markerAncestors = [];
        foreach ($local->diagnostics as $entry) {
            $path = (string)$entry->path;
            if (str_ends_with($path, '/value') && $this->emptyMarkerOwner($tree, substr($path, 0, -6)) !== null) {
                for ($at = substr($path, 0, -6); $at !== ''; $at = substr($at, 0, (int)strrpos($at, '/'))) {
                    $markerAncestors[$at] = true;
                }
            }
            if (in_array($entry->knownCode(), [DiagnosticCode::ImageAltUnknown, DiagnosticCode::ImageSrcUnknown], true)) {
                $imageWarnings[$path] = true;
            }
        }
        $merged = [];
        $lost = [];
        foreach ($rounds->diagnostics as $entry) {
            $path = (string)$entry->path;
            // C2-W-011 gives an unknown image field its own code instead of a generic field loss.
            if (isset($imageWarnings[$path]) && $entry->knownCode() === DiagnosticCode::FieldUnspellable) {
                continue;
            }
            if ($path === '' || isset($markerAncestors[$path])) {
                continue;
            }
            if ($entry->knownCode() === DiagnosticCode::StructureUnspellable) {
                $lost[$path] = true;
            }
            $merged[] = $entry;
        }
        // Distinct warnings may share a path. The final uniqueLosses() removes exact duplicates.
        foreach ($local->diagnostics as $entry) {
            $path = (string)$entry->path;
            if (!$this->independentLineLoss($tree, $path, $lost)) {
                continue;
            }
            $merged[] = $entry;
        }

        return new WriteResult($rounds->source, EntryOrder::sort($tree, $merged));
    }

    /**
     * C2-W-117: the rounds report a structure that the local write spells, where the write reads back as the tree
     * without the CRs at its line ends.
     *
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param \MarkupCarve\Carve\Writer\WriteResult $local
     * @param \MarkupCarve\Carve\Writer\WriteResult $rounds
     * @param array<string, mixed> $options
     */
    private function losesOnlyLineEnds(Node $tree, WriteResult $local, WriteResult $rounds, array $options): bool
    {
        if (!$this->reportsStructure($rounds) || $this->reportsStructure($local)) {
            return false;
        }
        $arrays = new ReadonlyInput(kinds: true, nodeIds: false);

        return TreeEquality::equal(
            BlankCrLines::withoutLineEnds($arrays->subtree($tree)),
            $arrays->subtree($this->compare->read($local->source, $options)),
        );
    }

    private function reportsStructure(WriteResult $result): bool
    {
        foreach ($result->diagnostics as $entry) {
            if ($entry->knownCode() === DiagnosticCode::StructureUnspellable) {
                return true;
            }
        }

        return false;
    }

    private function vanishingParagraph(Node $node): bool
    {
        return $node instanceof Paragraph && count($node->children) === 1 && $node->children[0] instanceof Text
            && $node->children[0]->value === "\r" && BraceBlock::of($node) === '' && BraceBlock::of($node->children[0]) === '';
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     * @param array<string, bool> $lost
     */
    private function lostParagraphBody(Node $node, string $path, array $lost): bool
    {
        $first = $path . '/children/0';

        return ($this->nodeRead->isPlainEmptyParagraph($node) && ($lost[$first] ?? false))
            || ((isset($lost[$first . '/value']) || ($lost[$first] ?? false)) && $this->vanishingParagraph($node));
    }

    /**
     * C2-W-124. Losing the first marker's only text can turn a list into a paragraph.
     * The marker loss already names that text. Do not report its wrapper a second time.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param \MarkupCarve\Carve\Ast\Node|null $read
     * @param string $path
     * @param array<string, bool> $lost
     */
    private function reportedBlockLoss(Node $node, ?Node $read, string $path, array $lost): bool
    {
        if ($lost[$path] ?? false) {
            return true;
        }
        if (!$read instanceof Paragraph || $node->type() !== NodeType::ListNode) {
            return false;
        }
        $first = '/children/0/children/0/children/0';
        if (!($lost[$path . $first] ?? false)) {
            return false;
        }
        $text = $this->nodeAt($node, $first);

        return $text instanceof Text && $text->value === "\r";
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param string $path
     * @param array<string, true> $lost
     */
    private function independentLineLoss(Node $tree, string $path, array $lost): bool
    {
        if (str_ends_with($path, '/value')) {
            // The local line check can assign a provisional value loss to the enclosing table or figure.
            $node = $this->nodeAt($tree, substr($path, 0, -6));
            if ($this->nodeRead->string($node, 'value') === null) {
                return false;
            }
        }
        while (($slash = strrpos($path, '/')) !== false) {
            $path = substr($path, 0, $slash);
            if (isset($lost[$path])) {
                return false;
            }
        }

        return true;
    }
}
