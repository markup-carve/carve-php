<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;

/**
 * @internal
 */
trait WriteLineEndLosses
{
    /**
     * A marker left without any body already has an exact loss in carriageReturnLosses().
     * Comparing the whole group there would report the enclosing list instead.
     */
    private function needsLineEndReadback(Node $tree, WriteResult $local): bool
    {
        if ($local->diagnostics === [] || !str_contains($local->source, "\r\n")) {
            return false;
        }
        foreach ($local->diagnostics as $entry) {
            $path = (string)$entry->path;
            if (str_ends_with($path, '/value') && $this->emptyMarkerOwner($tree, substr($path, 0, -6)) === null) {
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
        $markers = [];
        foreach ($local->diagnostics as $entry) {
            $path = (string)$entry->path;
            if (str_ends_with($path, '/value') && $this->emptyMarkerOwner($tree, substr($path, 0, -6)) !== null) {
                while (($slash = strrpos($path, '/')) !== false) {
                    $path = substr($path, 0, $slash);
                    $markers[$path] = true;
                }
            }
        }
        $entries = [];
        $lost = [];
        foreach ($rounds->diagnostics as $entry) {
            $path = (string)$entry->path;
            if ($path === '' || isset($markers[$path])) {
                continue;
            }
            $entries[$path] = $entry;
            if ($entry->code->value === 'structure-unspellable') {
                $lost[$path] = true;
            }
        }
        foreach ($local->diagnostics as $entry) {
            $path = (string)$entry->path;
            if (isset($entries[$path]) || !$this->independentLineLoss($tree, $path, $lost)) {
                continue;
            }
            $entries[$path] = $entry;
        }

        return new WriteResult($rounds->source, EntryOrder::sort($tree, array_values($entries)));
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
            if (!str_ends_with($this->nodeRead->value($node), "\r")) {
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
