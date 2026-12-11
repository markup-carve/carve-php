<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Diagnostics\Diagnostic;

/**
 * An empty text node that leaves its slot has a structural loss, not a field loss.
 *
 * @internal
 */
trait WriteTextFieldShape
{
    private function withLostTextShape(WriteResult $written, Node $tree): WriteResult
    {
        $candidates = [];
        foreach ($written->diagnostics as $at => $entry) {
            if ($entry->code !== 'field-unspellable' || $entry->path === null) {
                continue;
            }
            $end = strrpos($entry->path, '/');
            $path = $end === false ? '' : substr($entry->path, 0, $end);
            if (substr($entry->path, $end + 1) === 'value') {
                continue;
            }
            $node = $this->nodeAt($tree, $path);
            if ($node instanceof Text && $node->value === '') {
                $candidates[$at] = [$path, $node];
            }
        }
        if ($candidates === []) {
            return $written;
        }

        $read = $this->compare->unpositioned($written->source);
        $diagnostics = $written->diagnostics;
        foreach ($candidates as $at => [$path, $node]) {
            $other = $this->nodeAt($read, $path);
            if ($other instanceof Text && $other->value === $node->value) {
                continue;
            }
            $owner = $this->textSlotOwner($tree, $read, $path);
            if ($owner === null) {
                continue;
            }
            [$ownerPath, $ownerNode] = $owner;
            $entry = $diagnostics[$at];
            $type = $ownerNode->type()->value;
            $diagnostics[$at] = new Diagnostic(
                'structure-unspellable',
                $entry->severity,
                $entry->channel,
                "Carve source cannot spell a $type node here",
                $ownerPath,
                $entry->range,
                $entry->file,
            );
        }

        return new WriteResult($written->source, $diagnostics);
    }

    /**
     * @return array{string, \MarkupCarve\Carve\Ast\Node}|null
     */
    private function textSlotOwner(Node $tree, Node $read, string $textPath): ?array
    {
        $index = strrpos($textPath, '/');
        if ($index === false) {
            return null;
        }
        $slotPath = substr($textPath, 0, $index);
        $slotAt = strrpos($slotPath, '/');
        if ($slotAt === false) {
            return null;
        }
        $ownerPath = substr($slotPath, 0, $slotAt);
        $slot = substr($slotPath, $slotAt + 1);
        $owner = $this->nodeAt($tree, $ownerPath);
        $readOwner = $this->nodeAt($read, $ownerPath);
        if ($owner === null || $readOwner === null) {
            return null;
        }
        $expected = $this->nodeRead->nodes($owner, $slot);
        $actual = $this->nodeRead->nodes($readOwner, $slot);
        if ($expected === null || $actual === null || count($expected) === count($actual)) {
            return null;
        }

        return [$ownerPath, $owner];
    }
}
