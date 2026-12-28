<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\InlineExtension;

/**
 * Which extensions of a leaf read back are those of the tree with a `source`. It is written as it stands, so its spelling
 * tells them. A core extension of the tree can have the same one.
 *
 * @internal
 */
final class SourcedExtensions
{
    /**
     * @var array<string, array<string>> The paths of the extensions of the tree with a source, by its spelling.
     */
    private array $held = [];

    /**
     * @var array<string, array<string>> The paths of the extensions read back with such a spelling.
     */
    private array $back = [];

    /**
     * @var array<string, array<string>> The paths of the core extensions of the tree, by name.
     */
    private array $core = [];

    /**
     * @var array<string, int> The place of each extension of the tree in the order of the document.
     */
    private array $order = [];

    /**
     * Whether as many of each spelling and name are read back as the tree holds, so that no core one stands for another.
     */
    private bool $isWhole = true;

    private readonly NodePaths $paths;

    private readonly NodeRead $nodes;

    /**
     * @param \MarkupCarve\Carve\Writer\WrittenLeaf $tree
     * @param \MarkupCarve\Carve\Writer\WrittenLeaf $read
     * @param string $source The source that `$read` was read from.
     * @param array<string, true> $reported The paths of the nodes with a report. They are found last.
     */
    public function __construct(
        private readonly WrittenLeaf $tree,
        private readonly WrittenLeaf $read,
        string $source,
        private readonly array $reported,
    ) {
        $this->paths = new NodePaths();
        $this->nodes = new NodeRead();
        foreach ($tree->extensions as $key => $extensions) {
            // An array makes a number of a name of digits.
            $name = (string)$key;
            if ($this->addHeld($name, $extensions)) {
                $back = $read->extensions[$name] ?? [];
                $this->isWhole = $this->isWhole && count($back) === count($extensions);
                $this->addBack($name, $back, $source);
            }
        }
        $this->isWhole = $this->isWhole && array_map(count(...), $this->held) == array_map(count(...), $this->back);
        // The body of a source can hold its own name. The inner spelling is always the shorter one.
        uksort($this->held, static fn (string $one, string $other): int => strlen($other) <=> strlen($one));
    }

    /**
     * @return array<string, string> The path of one read back with the same spelling for each extension with a source.
     */
    public function readings(): array
    {
        $readings = [];
        foreach ($this->back as $spelling => $paths) {
            $readings += array_fill_keys($this->held[$spelling], $paths[0]);
        }

        return $readings;
    }

    /**
     * @return array<string> The paths of the extensions with a source.
     */
    public function paths(): array
    {
        return array_merge(...array_values($this->held));
    }

    /**
     * @return array<string, string> The path of the one read back for each extension with a source that stands.
     */
    public function pairs(NodePlaces $places): array
    {
        $pairs = [];
        $taken = [];
        $rivals = $this->rivals($places);
        foreach ($this->held as $spelling => $held) {
            $back = array_values(array_filter(
                $this->back[$spelling] ?? [],
                fn (string $path): bool => !$this->paths->isIn($path, $taken),
            ));
            if ($back === []) {
                continue;
            }
            $core = $rivals[$back[0]] ?? [];
            $all = [...$held, ...$core];
            $found = array_diff_key($this->paired($all, $back, $places), array_flip($core));
            $pairs += $found;
            $taken += array_fill_keys($found, true);
        }

        return $pairs;
    }

    /**
     * The paths of the extensions read back that have the place of one with a source, but another spelling.
     *
     * @param array<string, string> $pairs What `pairs()` gives.
     * @param \MarkupCarve\Carve\Writer\NodePlaces $places
     *
     * @return array<string>
     */
    public function altered(array $pairs, NodePlaces $places): array
    {
        $lost = [];
        foreach ($this->held as $spelling => $paths) {
            foreach (array_diff_key(array_flip($paths), $pairs, $this->reported) as $path => $at) {
                $lost[$this->nameOf($spelling)][] = $path;
            }
        }
        $taken = array_fill_keys($pairs, true);
        $altered = [];
        foreach ($lost as $name => $paths) {
            $back = array_filter(
                array_keys($this->read->extensions[$name] ?? []),
                fn (string $path): bool => !$this->paths->isIn($path, $taken),
            );
            $core = $this->core[$name] ?? [];
            array_push($altered, ...array_values(array_diff_key(
                $this->paired([...$paths, ...$core], array_values($back), $places),
                array_flip($core),
            )));
        }

        return $altered;
    }

    /**
     * One of `$back` for each of `$held`, those with a report last.
     *
     * @param array<string> $held
     * @param array<string> $back
     * @param \MarkupCarve\Carve\Writer\NodePlaces $places
     *
     * @return array<string, string>
     */
    private function paired(array $held, array $back, NodePlaces $places): array
    {
        usort($held, fn (string $one, string $other): int => $this->order[$one] <=> $this->order[$other]);
        $isReported = fn (string $path): bool => isset($this->reported[$path]);
        $reported = array_filter($held, $isReported);
        $pairs = $places->pairs(array_values(array_diff($held, $reported)), $back);
        $left = array_values(array_diff($back, $pairs));

        return $left === [] || $reported === [] ? $pairs : $pairs + $places->pairs(array_values($reported), $left);
    }

    private function nameOf(string $spelling): string
    {
        return substr($spelling, 0, (int)strpos($spelling, '['));
    }

    /**
     * The core extensions of the tree with the content of each extension read back in `$this->back`, by its path.
     *
     * @return array<string, array<string>>
     */
    private function rivals(NodePlaces $places): array
    {
        if ($this->isWhole || $this->back === [] || $this->core === []) {
            return [];
        }
        $read = $this->contents(array_map(crc32(...), $this->read->nodes), array_merge(...array_values($this->back)));
        $nodes = array_map(crc32(...), $this->tree->nodes);
        foreach ($this->readings() as $path => $reading) {
            $nodes[$path] = crc32($this->read->nodes[$reading]) + $read[$reading];
        }
        $held = $this->contents($nodes, array_merge(...array_values($this->core)));
        $core = [];
        foreach ($this->core as $name => $paths) {
            foreach ($paths as $path) {
                $core[$name . '[' . $held[$path] . ' ' . $places->heldText($path)][] = $path;
            }
        }
        $rivals = [];
        foreach ($this->back as $spelling => $paths) {
            $name = $this->nameOf($spelling);
            foreach ($paths as $path) {
                $rivals[$path] = $core[$name . '[' . $read[$path] . ' ' . $places->backText($path)] ?? [];
            }
        }

        return $rivals;
    }

    /**
     * What tells the nodes below each of `$paths` apart, in any order: the sum of their numbers.
     *
     * @param array<string, int> $nodes
     * @param array<string> $paths
     *
     * @return array<string, int> By path.
     */
    private function contents(array $nodes, array $paths): array
    {
        $contents = array_fill_keys($paths, 0);
        foreach ($nodes as $path => $node) {
            foreach (array_intersect_key($this->paths->above([$path]), $contents) as $above => $isAbove) {
                $contents[$above] += $node;
            }
        }

        return $contents;
    }

    /**
     * @param string $name
     * @param array<string, \MarkupCarve\Carve\Ast\Node\InlineExtension> $extensions In document order.
     *
     * @return bool Whether one of them has a source.
     */
    private function addHeld(string $name, array $extensions): bool
    {
        $hasSource = false;
        $core = [];
        foreach ($extensions as $path => $extension) {
            $this->order[$path] = count($this->order);
            if ($extension->source === null) {
                $core[] = $path;
            } else {
                $hasSource = true;
                $this->held[$name . '[' . $this->folded($extension->source->body)][] = $path;
            }
        }
        if ($hasSource && $core !== []) {
            $this->core[$name] = $core;
        }

        return $hasSource;
    }

    /**
     * @param string $name
     * @param array<string, \MarkupCarve\Carve\Ast\Node\InlineExtension> $extensions
     * @param string $source
     */
    private function addBack(string $name, array $extensions, string $source): void
    {
        foreach ($extensions as $path => $extension) {
            $spelling = $name . '[' . $this->folded($this->bodyIn($source, $name, $extension));
            if (isset($this->held[$spelling])) {
                $this->back[$spelling][] = $path;
            }
        }
    }

    /**
     * What stands between the brackets of `$extension`.
     */
    private function bodyIn(string $source, string $name, InlineExtension $extension): string
    {
        $pos = $this->nodes->pos($extension);
        if ($pos === null) {
            return '';
        }
        $start = $pos->startOffset + strlen($name) + 2;
        $last = $extension->children[count($extension->children) - 1] ?? null;
        $from = $last instanceof Node ? $this->nodes->pos($last)?->endOffset : null;
        $end = strpos($source, ']', $from ?? $start);

        return $end === false ? '' : substr($source, $start, $end - $start);
    }

    /**
     * `$body` without what the lines and the cells around it add: blanks and quote marks at a line end, and the backslash of
     * a pipe.
     */
    private function folded(string $body): string
    {
        return (string)preg_replace('/[ \t]*(?:\r\n?|\n)[ \t>]*/', "\n", str_replace('\\|', '|', $body));
    }
}
