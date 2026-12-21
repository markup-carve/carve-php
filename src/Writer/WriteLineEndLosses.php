<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Diagnostics\DiagnosticCode;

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
        $affected = [];
        $tables = [];
        $imageWarnings = [];
        foreach ($local->diagnostics as $entry) {
            $path = (string)$entry->path;
            if (in_array($entry->knownCode(), [DiagnosticCode::ImageAltUnknown, DiagnosticCode::ImageSrcUnknown], true)) {
                $imageWarnings[$path] = true;
            }
            if (!str_ends_with($path, '/value')) {
                continue;
            }
            $owner = substr($path, 0, -6);
            if ($this->emptyMarkerOwner($tree, $owner) !== null) {
                continue;
            }
            // The row comparison also detects independent sibling losses inside a pipe cell.
            $container = $this->lineLossContainer($tree, $owner);
            if ($container !== null) {
                $tables[$container] = true;
            }
            while (($slash = strrpos($path, '/')) !== false) {
                $affected[$path] = true;
                $path = substr($path, 0, $slash);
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
            if (!$this->affectedLineLoss($path, $affected, $tables) && !$this->insideCell($tree, $path)) {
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

    private function insideCell(Node $tree, string $path): bool
    {
        // A line comment can consume later siblings even when its own value needed no trimming.
        $node = $tree;
        foreach (array_slice(explode('/', $path), 1) as $step) {
            $node = $this->nodeRead->step($node, $step);
            if ($node === null) {
                break;
            }
            if ($node instanceof Node && $node->type() === NodeType::CellParagraph) {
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

    private function lineLossContainer(Node $tree, string $owner): ?string
    {
        if ($this->nodeRead->is($this->nodeAt($tree, $owner), NodeType::Table)) {
            return $owner;
        }
        $parent = dirname($owner, 2);
        if ($this->nodeRead->is($this->nodeAt($tree, $parent), NodeType::CellParagraph)) {
            return $parent;
        }

        return null;
    }

    /**
     * @param string $path
     * @param array<string, true> $affected
     * @param array<string, true> $tables
     */
    private function affectedLineLoss(string $path, array $affected, array $tables): bool
    {
        if (isset($affected[$path])) {
            return true;
        }
        $slash = strrpos($path, '/');
        if ($slash !== false && !ctype_digit(substr($path, $slash + 1)) && isset($affected[substr($path, 0, $slash)])) {
            return true;
        }
        while (($slash = strrpos($path, '/')) !== false) {
            $path = substr($path, 0, $slash);
            if (isset($tables[$path])) {
                return true;
            }
        }

        return false;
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
