<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\ProseMirror;

use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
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
                (new WriterInput())->node($tree);

                return $tree;
            } catch (CarveTreeError $e) {
                if (!$this->take($tree, $e->path)) {
                    throw $e;
                }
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
     * @param array<DecodedValue> $tree
     * @param string $pointer
     */
    private function take(array &$tree, string $pointer): bool
    {
        $segments = $pointer === '' ? [] : array_slice(explode('/', $pointer), 1);
        $current = &$tree;
        $list = null;
        $at = null;
        $depth = 0;
        foreach ($segments as $i => $segment) {
            if (!is_array($current) || !array_key_exists($segment, $current)) {
                break;
            }
            if (array_is_list($current) && is_array($current[$segment])) {
                $list = &$current;
                $at = (int)$segment;
                $depth = $i;
            }
            $current = &$current[$segment];
        }
        if (is_array($current) && array_is_list($current)) {
            foreach ($current as $index => $item) {
                if (is_array($item) && !is_string($item['type'] ?? null)) {
                    $list = &$current;
                    $at = $index;
                    $depth = count($segments);

                    break;
                }
            }
        }
        if ($list === null) {
            return false;
        }
        $parent = $this->original('/' . implode('/', array_slice($segments, 0, $depth)));
        $parent = $parent === '/' ? '' : $parent;
        $index = $this->originalIndex($parent, $at);
        $type = is_array($list[$at]) && is_string($list[$at]['type'] ?? null) ? $list[$at]['type'] : '';
        $this->removed[$parent][] = $index;
        sort($this->removed[$parent]);
        array_splice($list, $at, 1);
        $this->losses[] = new Diagnostic(
            'structure-unspellable',
            Severity::Warning,
            Channel::RenderLoss,
            "Carve source cannot spell a $type node here",
            $parent . '/' . $index,
        );

        return true;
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
            $entry->code,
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
