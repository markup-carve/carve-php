<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

/**
 * How the paths of nodes stand to each other.
 *
 * @internal
 */
final readonly class NodePaths
{
    /**
     * @param array<string> $paths
     *
     * @return array<string, true> Each path above one of `$paths`.
     */
    public function above(array $paths): array
    {
        $above = [];
        foreach ($paths as $path) {
            $at = $this->parent($path);
            while ($at !== '' && !isset($above[$at])) {
                $above[$at] = true;
                $at = $this->parent($at);
            }
        }

        return $above;
    }

    /**
     * @param array<string, string> $lost Nodes by path.
     * @param array<string, string> $nodes All nodes, those of `$lost` included.
     *
     * @return array<string, true> Each path above one of `$lost` that is not equal to it.
     */
    public function aboveOther(array $lost, array $nodes): array
    {
        $below = [];
        $mixed = [];
        foreach ($lost as $path => $node) {
            $at = $this->parent($path);
            // Two different nodes below a path decide for all above it, so none is passed a third time.
            while ($at !== '' && !isset($below[$at][$node]) && !isset($mixed[$at])) {
                if (isset($below[$at])) {
                    $mixed[$at] = true;
                }
                $below[$at][$node] = true;
                $at = $this->parent($at);
            }
        }
        $above = [];
        foreach ($below as $at => $found) {
            if (isset($mixed[$at]) || !isset($nodes[$at], $found[$nodes[$at]])) {
                $above[$at] = true;
            }
        }

        return $above;
    }

    /**
     * Whether `$path` is one of `$paths` or stands below one.
     *
     * @param string $path
     * @param array<string, true> $paths
     */
    public function isIn(string $path, array $paths): bool
    {
        while ($path !== '' && !isset($paths[$path])) {
            $path = $this->parent($path);
        }

        return $path !== '';
    }

    private function parent(string $path): string
    {
        return substr($path, 0, (int)strrpos($path, '/'));
    }
}
