<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use Closure;
use MarkupCarve\Carve\Diagnostics\DiagnosticCode;

/**
 * C2-W-117: the inline nodes of a tree that a write loses without a report.
 *
 * @internal
 */
final class SilentLosses
{
    /**
     * @var array<string, true> The paths of the nodes with a report.
     */
    private array $reported = [];

    /**
     * @var array<string, true> The paths of the nodes with a report below them. They can read back with other content.
     */
    private array $changed = [];

    private readonly string $source;

    private readonly NodePaths $paths;

    public function __construct(WriteResult $written)
    {
        $this->source = $written->source;
        $this->paths = new NodePaths();
        foreach ($written->diagnostics as $entry) {
            $path = (string)$entry->path;
            if ($entry->knownCode() === DiagnosticCode::StructureUnspellable) {
                $this->reported[$path] = true;
            }
            for ($at = $path; $at !== '' && !isset($this->changed[$at]); $at = substr($at, 0, (int)strrpos($at, '/'))) {
                $this->changed[$at] = true;
            }
        }
    }

    /**
     * The nodes of the leaf `$held` that have no report and do not stand in the leaf `$back`. One with a loss below it can
     * read back with other content, so it takes any node of its name that no other one takes, and one with a reported name
     * any of its type. What a copied citation reads as takes its own nodes, so that none of them stands for one of the tree.
     *
     * @return array<string> Their paths.
     */
    public function in(WrittenLeaf $held, WrittenLeaf $back): array
    {
        $nodes = array_diff_key($held->nodes, $this->reported);
        if ($held->extensions === [] && array_values($nodes) === array_values($back->nodes)) {
            return [];
        }
        $sourced = new SourcedExtensions($held, $back, $this->source, $this->reported);
        $places = new NodePlaces($held, $back, $sourced->readings());
        // One with a source reads back as its name with other content.
        $read = $this->outside($back->nodes, array_fill_keys($sourced->pairs($places), true));
        $same = static fn (string $node): string => $node;
        // What a copied citation holds stands as it is, so it chooses first. Text beside it can keep that from reading as nodes.
        $cited = array_intersect_key($nodes, $held->citedPaths);
        $cited = $cited === [] ? [] : array_diff_key($cited, $this->matched($nodes, $read, $same, $places)[1]);
        $read = $this->matched($cited, $read, $same, $places)[0];
        $nodes = array_diff_key($nodes, $held->citedPaths);
        $missing = $this->matched($nodes, $read, $same, $places)[1];
        if ($missing === []) {
            return [];
        }
        // One with a loss below it can read as another node does, so it chooses last. Where it stands and is equal to the
        // lost one, their places have told them apart.
        $above = $this->paths->aboveOther($missing, $nodes) + array_intersect_key($missing, $this->paths->above(array_keys($missing)));
        $isChanged = fn (string $path): bool => isset($this->changed[$path]) || isset($above[$path]);
        $changed = array_filter($nodes, $isChanged, ARRAY_FILTER_USE_KEY);
        [$left, $missing] = $this->matched(array_diff_key($nodes, $changed), $read, $same, $places);
        [$left, $changed] = $this->matched($changed, $left, $same, $places);
        [$left, $renamed] = $this->matched($changed, $left, $this->nameOf(...), $places);
        $named = array_filter($renamed, $this->hasReportedName(...), ARRAY_FILTER_USE_KEY);
        $gone = $this->matched($named, $left, $this->typeOf(...), $places)[1];

        return array_keys($missing + array_diff_key($renamed, $named) + $gone);
    }

    /**
     * Takes one of `$back` for each of `$nodes` that is the same by `$by`.
     *
     * @param array<string, string> $nodes
     * @param array<string, string> $back
     * @param \Closure(string): string $by
     * @param \MarkupCarve\Carve\Writer\NodePlaces $places Tells which of several nodes that are the same found one.
     *
     * @return array{array<string, string>, array<string, string>} What is left of `$back`, and those of `$nodes` that found none.
     */
    private function matched(array $nodes, array $back, Closure $by, NodePlaces $places): array
    {
        if ($nodes === []) {
            return [$back, []];
        }
        $held = [];
        foreach ($nodes as $path => $node) {
            $held[$by($node)][] = $path;
        }
        $read = [];
        foreach ($back as $path => $node) {
            $read[$by($node)][] = $path;
        }
        foreach ($held as $name => $paths) {
            foreach ($places->pairs($paths, $read[$name] ?? []) as $path => $found) {
                unset($nodes[$path], $back[$found]);
            }
        }

        return [$back, $nodes];
    }

    /**
     * Those of `$nodes` that are not at or below one of `$paths`.
     *
     * @param array<string, string> $nodes
     * @param array<string, true> $paths
     *
     * @return array<string, string>
     */
    private function outside(array $nodes, array $paths): array
    {
        return $paths === [] ? $nodes
            : array_filter($nodes, fn (string $path): bool => !$this->paths->isIn($path, $paths), ARRAY_FILTER_USE_KEY);
    }

    private function hasReportedName(string $path): bool
    {
        foreach (['key', ...WrittenLeaves::NAMING_FIELDS] as $field) {
            if (isset($this->changed[$path . '/' . $field])) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, string> $held What tells the definitions of the tree apart, by path.
     * @param array<string, string> $back The same for its source.
     *
     * @return array<string> The paths of the lost definitions without a report on them or below.
     */
    public function definitions(array $held, array $back): array
    {
        $left = array_count_values($back);
        $lost = [];
        foreach (array_diff_key($held, $this->changed) as $path => $definition) {
            $left[$definition] = ($left[$definition] ?? 0) - 1;
            if ($left[$definition] < 0) {
                $lost[] = $path;
            }
        }

        return $lost;
    }

    /**
     * What tells `$node` apart without its content.
     */
    private function nameOf(string $node): string
    {
        return substr($node, 0, (int)strpos($node, WrittenLeaf::CONTENT));
    }

    private function typeOf(string $node): string
    {
        return explode(' ', $this->nameOf($node), 2)[0];
    }
}
