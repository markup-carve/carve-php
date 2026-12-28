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

    /**
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     */
    public function __construct(array $diagnostics)
    {
        foreach ($diagnostics as $entry) {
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
     * any of its type.
     *
     * @return array<string> Their paths.
     */
    public function in(WrittenLeaf $held, WrittenLeaf $back): array
    {
        $nodes = array_diff_key($held->nodes, $this->reported);
        if (array_values($nodes) === array_values($back->nodes)) {
            return [];
        }
        $same = static fn (string $node): string => $node;
        $missing = $this->matched($nodes, $back->nodes, $same)[1];
        if ($missing === []) {
            return [];
        }
        // One with a loss below it can read as another node does, so it chooses last.
        $changed = array_intersect_key($nodes, $this->changed + $this->above($missing));
        [$left, $missing] = $this->matched(array_diff_key($nodes, $changed), $back->nodes, $same);
        [$left, $changed] = $this->matched($changed, $left, $same);
        [$left, $renamed] = $this->matched($changed, $left, $this->nameOf(...));
        $named = array_filter($renamed, $this->hasReportedName(...), ARRAY_FILTER_USE_KEY);
        $gone = $this->matched($named, $left, $this->typeOf(...))[1];

        return array_keys($missing + array_diff_key($renamed, $named) + $gone);
    }

    /**
     * @param array<string, string> $nodes
     *
     * @return array<string, true> Each path above one of `$nodes`.
     */
    private function above(array $nodes): array
    {
        $above = [];
        foreach (array_keys($nodes) as $path) {
            $at = substr($path, 0, (int)strrpos($path, '/'));
            while ($at !== '' && !isset($above[$at])) {
                $above[$at] = true;
                $at = substr($at, 0, (int)strrpos($at, '/'));
            }
        }

        return $above;
    }

    /**
     * Takes one of `$back` for each of `$nodes` that is the same by `$by`.
     *
     * @param array<string, string> $nodes
     * @param array<string, string> $back
     * @param \Closure(string): string $by
     *
     * @return array{array<string, string>, array<string, string>} What is left of `$back`, and those of `$nodes` that found none.
     */
    private function matched(array $nodes, array $back, Closure $by): array
    {
        if ($nodes === []) {
            return [$back, []];
        }
        $places = [];
        foreach ($back as $path => $node) {
            $places[$by($node)][] = $path;
        }
        $missing = [];
        foreach ($nodes as $path => $node) {
            $name = $by($node);
            if (($places[$name] ?? []) === []) {
                $missing[$path] = $node;
            } else {
                unset($back[array_pop($places[$name])]);
            }
        }

        return [$back, $missing];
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
