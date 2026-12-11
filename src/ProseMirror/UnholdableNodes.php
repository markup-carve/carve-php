<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\ProseMirror;

use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\RecordCode;
use MarkupCarve\Carve\Diagnostics\Severity;
use MarkupCarve\Carve\Json\CarveTreeError;
use MarkupCarve\Carve\Writer\WriteResult;
use MarkupCarve\Carve\Writer\WriterInput;

/**
 * The nodes of a host tree that no readonly node can hold: a host `toTree` result can be one. Each is taken out of the
 * tree and reported as `structure-unspellable` at its path in the tree as the host gave it; the writer writes the rest.
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 *
 * @internal
 */
final class UnholdableNodes
{
    /**
     * The original indices taken out of each list, by the list's original path.
     *
     * @var array<string, array<int>>
     */
    private array $removed = [];

    /**
     * @var array<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    private array $losses = [];

    /**
     * The tree without the nodes no readonly node can hold.
     *
     * @param array<string, DecodedValue> $tree
     *
     * @throws \MarkupCarve\Carve\Json\CarveTreeError Where the root itself cannot be held.
     *
     * @return array<string, DecodedValue>
     */
    public function strip(array $tree): array
    {
        while (true) {
            try {
                (new WriterInput())->document($tree);

                return $tree;
            } catch (CarveTreeError $e) {
                $tree = $this->take($tree, $e->path) ?? throw $e;
            }
        }
    }

    /**
     * The write of the stripped tree with its paths in the host tree and the taken nodes reported.
     */
    public function report(WriteResult $written): WriteResult
    {
        $diagnostics = $this->losses;
        foreach ($written->diagnostics as $entry) {
            $diagnostics[] = $entry->path === null || $entry->path === '' ? $entry : $this->withPath($entry, $this->original($entry->path));
        }
        usort($diagnostics, fn (Diagnostic $a, Diagnostic $b): int => $this->compare((string)$a->path, (string)$b->path));

        return new WriteResult($written->source, $diagnostics);
    }

    /**
     * Takes out the deepest list item on `$pointer`, or the item of the list it names that is no node.
     *
     * @param array<string, DecodedValue> $tree
     * @param string $pointer
     *
     * @return array<string, DecodedValue>|null The tree without the item, or null where no item can be taken out.
     */
    private function take(array $tree, string $pointer): ?array
    {
        $segments = $pointer === '' ? [] : array_slice(explode('/', $pointer), 1);
        [$depth, $at, $item] = $this->target($tree, $segments);
        if ($at === null) {
            return null;
        }
        $parent = $this->original('/' . implode('/', array_slice($segments, 0, $depth)));
        $parent = $parent === '/' ? '' : $parent;
        $index = $this->originalIndex($parent, $at);
        $type = is_array($item) && is_string($item['type'] ?? null) ? $item['type'] : '';
        $this->removed[$parent][] = $index;
        sort($this->removed[$parent]);
        $this->losses[] = new Diagnostic(
            new RecordCode(
                'structure-unspellable',
            ),
            Severity::Warning,
            Channel::RenderLoss,
            "Carve source cannot spell a $type node here",
            $parent . '/' . $index,
        );

        return $this->without($tree, array_slice($segments, 0, $depth), $at);
    }

    /**
     * The list item `take()` takes out: the depth of its list on the pointer, its index and the item.
     *
     * @param array<string, DecodedValue> $tree
     * @param array<string> $segments
     *
     * @return array{0: int, 1: int|null, 2: DecodedValue}
     */
    private function target(array $tree, array $segments): array
    {
        $found = [0, null, null];
        $current = $tree;
        foreach ($segments as $i => $segment) {
            if (!is_array($current) || !array_key_exists($segment, $current)) {
                break;
            }
            if (array_is_list($current) && is_array($current[$segment])) {
                $found = [$i, (int)$segment, $current[$segment]];
            }
            $current = $current[$segment];
        }
        if (is_array($current) && array_is_list($current)) {
            foreach ($current as $index => $item) {
                if (is_array($item) && !is_string($item['type'] ?? null)) {
                    return [count($segments), $index, $item];
                }
            }
        }

        return $found;
    }

    /**
     * `$value` without item `$at` of the list at `$segments`.
     *
     * @template TKey of array-key
     *
     * @param array<TKey, DecodedValue> $value
     * @param array<string> $segments
     * @param int $at
     *
     * @return array<TKey, DecodedValue>
     */
    private function without(array $value, array $segments, int $at): array
    {
        if ($segments === []) {
            array_splice($value, $at, 1);

            return $value;
        }
        $segment = array_shift($segments);
        $child = $value[$segment] ?? null;
        if (is_array($child)) {
            $value[$segment] = $this->without($child, $segments, $at);
        }

        return $value;
    }

    /**
     * The path in the host tree of a path in the stripped tree.
     */
    private function original(string $path): string
    {
        $out = '';
        foreach ($path === '' ? [] : array_slice(explode('/', $path), 1) as $segment) {
            $out .= '/' . (ctype_digit($segment) ? (string)$this->originalIndex($out, (int)$segment) : $segment);
        }

        return $out === '' ? $path : $out;
    }

    private function originalIndex(string $list, int $index): int
    {
        foreach ($this->removed[$list] ?? [] as $taken) {
            if ($taken <= $index) {
                $index++;
            }
        }

        return $index;
    }

    private function withPath(Diagnostic $entry, string $path): Diagnostic
    {
        return new Diagnostic(
            new RecordCode(
                $entry->code->value,
            ),
            $entry->severity,
            $entry->channel,
            $entry->message,
            $path,
            $entry->range,
            $entry->file,
            $entry->foreignType,
            $entry->includedBy,
            $entry->sourceLine,
            $entry->fidelity,
            $entry->confidence,
        );
    }

    /**
     * Pointer order: segment by segment, list indices by number.
     */
    private function compare(string $a, string $b): int
    {
        $left = explode('/', $a);
        $right = explode('/', $b);
        foreach ($left as $i => $segment) {
            if (!isset($right[$i])) {
                return 1;
            }
            if ($segment !== $right[$i]) {
                return ctype_digit($segment) && ctype_digit($right[$i])
                    ? (int)$segment <=> (int)$right[$i] : strcmp($segment, $right[$i]);
            }
        }

        return count($left) <=> count($right);
    }
}
