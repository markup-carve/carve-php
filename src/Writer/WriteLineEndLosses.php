<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\NodeType;

/**
 * @internal
 */
trait WriteLineEndLosses
{
    /**
     * A marker left without any body already has an exact loss in carriageReturnLosses().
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
        foreach ($local->diagnostics as $entry) {
            $path = (string)$entry->path;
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
        $entries = [];
        $lost = [];
        foreach ($rounds->diagnostics as $entry) {
            $path = (string)$entry->path;
            // A disappearing block can shift a surviving sibling onto a different comparison path.
            if (!$this->affectedLineLoss($path, $affected, $tables)) {
                continue;
            }
            $entries[$path] = $entry;
            if ($entry->code->value === 'structure-unspellable') {
                $lost[$path] = true;
            }
        }
        $merged = array_values($entries);
        foreach ($local->diagnostics as $entry) {
            $path = (string)$entry->path;
            if (isset($entries[$path]) || !$this->independentLineLoss($tree, $path, $lost)) {
                continue;
            }
            $merged[] = $entry;
        }

        return new WriteResult($rounds->source, EntryOrder::sort($tree, $merged));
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
            if ($node === null || !property_exists($node, 'value')) {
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
