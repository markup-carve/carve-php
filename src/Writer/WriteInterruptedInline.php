<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use Generator;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Code;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Diagnostics\Diagnostic;

/**
 * Reconcile provisional multiline code warnings before the block audit (C2-W-124).
 *
 * @internal
 */
trait WriteInterruptedInline
{
    private function multilineWarning(Node $tree, Diagnostic $entry): bool
    {
        if ($entry->code->value !== 'field-unspellable' || !str_ends_with((string)$entry->path, '/value')) {
            return false;
        }
        $node = $this->nodeAt($tree, substr((string)$entry->path, 0, -6));

        return $node instanceof Code && str_contains($node->value, "\n");
    }

    private function reconcileMultilineCode(WriteResult $written, Node $tree, Node $read): WriteResult
    {
        $state = new State($this->facts(null), false, false, $this->text, $this->compare);
        $kept = [];
        $indexed = [];
        $survivors = [];
        $replaced = [];
        foreach ($written->diagnostics as $entry) {
            $warning = $this->multilineWarning($tree, $entry);
            $container = $entry->code->value === 'structure-unspellable';
            if (!$warning && !$container) {
                $kept[] = $entry;

                continue;
            }
            $at = substr((string)$entry->path, 0, -6);
            $parent = $container ? $entry->path : $this->paragraphContainer($tree, $at);
            if ($parent !== null && !isset($indexed[$parent])) {
                $indexed[$parent] = true;
                $count = count($state->losses);
                $survivors += $this->splitCodePaths($tree, $read, $parent, $state);
                if (count($state->losses) > $count) {
                    $replaced[$parent] = true;
                }
            }
            if ($container) {
                if (!isset($replaced[$parent])) {
                    $kept[] = $entry;
                }

                continue;
            }
            $actual = $this->nodeAt($read, $at);
            $code = $this->nodeAt($tree, $at);
            if (!isset($survivors[$at]) && !($actual instanceof Code && $code instanceof Code && $actual->value === $code->value)) {
                $kept[] = $entry;
            }
        }

        return new WriteResult($written->source, EntryOrder::sort($tree, [...$kept, ...$state->losses]));
    }

    private function paragraphContainer(Node $tree, string $at): ?string
    {
        while (($end = strrpos($at, '/children/')) !== false) {
            $at = substr($at, 0, $end);
            if ($this->nodeAt($tree, $at) instanceof Paragraph) {
                return substr($at, 0, (int)strrpos($at, '/children/'));
            }
        }

        return null;
    }

    /**
     * A split shifts all later paragraphs. Pair the code occurrences across their fragments once per container.
     *
     * @return array<string, true>
     */
    private function splitCodePaths(Node $tree, Node $read, string $parent, State $state): array
    {
        $before = $this->nodeAt($tree, $parent);
        $after = $this->nodeAt($read, $parent);
        if (
            $before === null || $after === null || $before->type() !== $after->type()
            || count($this->nodeRead->childList($after)) <= count($this->nodeRead->childList($before))
        ) {
            return [];
        }
        $original = $this->codeOccurrences($before, $parent);
        $actual = array_values($this->codeOccurrences($after, $parent));
        if (count($original) !== count($actual)) {
            return [];
        }
        $survived = [];
        $ordinal = 0;
        foreach ($original as $path => $code) {
            $other = $actual[$ordinal++];
            if ($code->value === $other->value && str_contains($code->value, "\n")) {
                $survived[$path] = true;
            }
        }
        if ($survived !== []) {
            $this->compareFragments($before, $after, $parent, $state);
        }

        return $survived;
    }

    /**
     * Text can coalesce with an orphaned opener. Walk the other inlines across fragments, including
     * surviving siblings between the code and the interruption and later losses in the same paragraph.
     */
    private function compareFragments(Node $before, Node $after, string $parent, State $state): void
    {
        $actual = $this->fragmentInlines($after, $parent);
        foreach ($this->fragmentInlines($before, $parent) as $path => $inline) {
            $read = $actual->valid() ? $actual->current() : null;
            if ($read !== null && $this->sameInline($inline, $read)) {
                $actual->next();

                continue;
            }
            if (!$this->hasInlineBreak($inline)) {
                continue;
            }
            $state->lose($path, $inline->type()->value, null);
            // The contents of a missing wrapper may now be direct children of the paragraph.
            foreach ($this->nodeRead->childList($inline) as $child) {
                $outside = $actual->valid() ? $actual->current() : null;
                if ($outside !== null && $this->sameInline($child, $outside)) {
                    $actual->next();
                }
            }
        }
    }

    private function sameInline(Node $expected, Node $actual): bool
    {
        return $expected->type() === $actual->type()
            && $this->nodeRead->string($expected, 'alt') === $this->nodeRead->string($actual, 'alt')
            && $this->nodeRead->string($expected, 'value') === $this->nodeRead->string($actual, 'value');
    }

    private function hasInlineBreak(Node $node): bool
    {
        foreach (['alt', 'value'] as $field) {
            if (str_contains((string)$this->nodeRead->string($node, $field), "\n")) {
                return true;
            }
        }
        foreach ($this->nodeRead->childList($node) as $child) {
            if ($this->hasInlineBreak($child)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return \Generator<string, \MarkupCarve\Carve\Ast\Node>
     */
    private function fragmentInlines(Node $parent, string $path): Generator
    {
        foreach ($this->nodeRead->childList($parent) as $block => $paragraph) {
            if (!$paragraph instanceof Paragraph) {
                continue;
            }
            foreach ($this->nodeRead->childList($paragraph) as $index => $inline) {
                if (!$inline instanceof Text && !$inline instanceof SoftBreak) {
                    yield $path . '/children/' . $block . '/children/' . $index => $inline;
                }
            }
        }
    }

    /**
     * @return array<string, \MarkupCarve\Carve\Ast\Node\Code>
     */
    private function codeOccurrences(Node $parent, string $path): array
    {
        $result = [];
        foreach ($this->fragmentInlines($parent, $path) as $at => $inline) {
            foreach ($this->paragraphCodes($inline, $at) as $pointer => $code) {
                $result[$pointer] = $code;
            }
        }

        return $result;
    }

    /**
     * @return \Generator<string, \MarkupCarve\Carve\Ast\Node\Code>
     */
    private function paragraphCodes(Node $node, string $path): Generator
    {
        if ($node instanceof Code) {
            yield $path => $node;
        }
        foreach ($this->nodeRead->childList($node) as $index => $child) {
            yield from $this->paragraphCodes($child, $path . '/children/' . $index);
        }
    }
}
