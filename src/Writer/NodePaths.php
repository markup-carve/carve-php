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
