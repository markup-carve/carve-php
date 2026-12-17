<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use Generator;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Code;
use MarkupCarve\Carve\Ast\Node\Paragraph;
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
        $actual = $this->codeOccurrences($after, $parent);
        if (count($original) !== count($actual)) {
            return [];
        }
        $survived = [];
        foreach ($original as $ordinal => [$code, $path, $paragraph, $index, $block]) {
            [$other, , $fragment, $slot, $position] = $actual[$ordinal];
            if ($code->value !== $other->value || $position < $block || !str_contains($code->value, "\n")) {
                continue;
            }
            $survived[$path] = true;
            $lost = $this->interruptedIndex($paragraph, $index, $fragment, $slot);
            if ($lost !== null) {
                $inline = $paragraph->children[$lost];
                $state->lose($parent . '/children/' . $block . '/children/' . $lost, $inline->type()->value, null);
            }
        }

        return $survived;
    }

    private function interruptedIndex(Paragraph $paragraph, int $index, Paragraph $fragment, int $slot): ?int
    {
        $root = $paragraph->children[$index];
        $read = $fragment->children[$slot];
        if (!$root instanceof Code && $read instanceof Code) {
            return $index;
        }
        if ($root->type() !== $read->type()) {
            return null;
        }
        $index++;
        $slot++;
        while (($paragraph->children[$index] ?? null) instanceof Text) {
            $original = $paragraph->children[$index];
            $index++;
            $text = $fragment->children[$slot] ?? null;
            if ($text instanceof Text && $text->value === $original->value) {
                $slot++;
            }
        }
        $next = $paragraph->children[$index] ?? null;
        $actual = $fragment->children[$slot] ?? null;
        if ($next === null || !$actual instanceof Text) {
            return null;
        }

        return $index;
    }

    /**
     * @return list<array{\MarkupCarve\Carve\Ast\Node\Code, string, \MarkupCarve\Carve\Ast\Node\Paragraph, int, int}>
     */
    private function codeOccurrences(Node $parent, string $path): array
    {
        $result = [];
        foreach ($this->nodeRead->childList($parent) as $block => $paragraph) {
            if (!$paragraph instanceof Paragraph) {
                continue;
            }
            foreach ($this->nodeRead->childList($paragraph) as $index => $inline) {
                $at = $path . '/children/' . $block . '/children/' . $index;
                foreach ($this->paragraphCodes($inline, $at) as $pointer => $code) {
                    $result[] = [$code, $pointer, $paragraph, $index, $block];
                }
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
