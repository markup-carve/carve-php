<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\RecordCode;

/**
 * Classify text attribute suffixes absorbed into values and empty text that leaves its slot.
 *
 * @internal
 */
trait WriteTextFieldShape
{
    private function withAbsorbedTextAttribute(WriteResult $written, Node $tree): WriteResult
    {
        $read = null;
        $diagnostics = $written->diagnostics;
        foreach ($diagnostics as $at => $entry) {
            if ($entry->code->value !== 'structure-unspellable' || $entry->path === null) {
                continue;
            }
            $owner = $this->nodeAt($tree, $entry->path);
            if ($owner === null) {
                continue;
            }
            $read ??= $this->compare->unpositioned($written->source);
            $readOwner = $this->nodeAt($read, $entry->path);
            if ($readOwner === null) {
                continue;
            }
            $absorbed = $this->oneAbsorbedText($owner, $readOwner, $entry->path);
            if ($absorbed === null) {
                continue;
            }
            [$path, $expected, $actual] = $absorbed;
            $normalized = $this->replaceAbsorbedText($owner, $expected, $actual);
            if (!$this->compare->readEquals($readOwner, $normalized)) {
                continue;
            }
            $diagnostics[$at] = new Diagnostic(
                new RecordCode(
                    'field-unspellable',
                ),
                $entry->severity,
                $entry->channel,
                'Carve source cannot spell the value field of a text node here',
                $path . '/value',
                $entry->range,
                $entry->file,
            );
        }

        return new WriteResult($written->source, $diagnostics);
    }

    /**
     * @return array{string, \MarkupCarve\Carve\Ast\Node\Text, \MarkupCarve\Carve\Ast\Node\Text}|null
     */
    private function oneAbsorbedText(Node $expected, Node $actual, string $path): ?array
    {
        $pending = [[$expected, $path]];
        $found = null;
        while ($pending !== []) {
            [$node, $at] = array_pop($pending);
            if ($node instanceof Text) {
                $other = $this->nodeAt($actual, substr($at, strlen($path)));
                $suffix = BraceBlock::of($node);
                if ($other instanceof Text && $suffix !== '' && $other->value === $node->value . $suffix) {
                    if ($found !== null) {
                        return null;
                    }
                    $found = [$at, $node, $other];
                }

                continue;
            }
            foreach ($this->nodeRead->childList($node) as $index => $child) {
                $pending[] = [$child, $at . '/children/' . $index];
            }
        }

        return $found;
    }

    private function replaceAbsorbedText(Node $node, Text $target, Text $actual): Node
    {
        if ($node === $target) {
            return $this->nodeRead->with($target, [
                'value' => $actual->value,
                'attrs' => $actual->attrs,
                'lang' => $actual->lang,
            ]);
        }
        $children = $this->nodeRead->childList($node);
        foreach ($children as $index => $child) {
            $children[$index] = $this->replaceAbsorbedText($child, $target, $actual);
        }

        return $children === [] ? $node : $this->nodeRead->withChildren($node, $children);
    }

    private function withLostTextShape(WriteResult $written, Node $tree): WriteResult
    {
        $candidates = [];
        foreach ($written->diagnostics as $at => $entry) {
            if ($entry->code->value !== 'field-unspellable' || $entry->path === null) {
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
                new RecordCode(
                    'structure-unspellable',
                ),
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
