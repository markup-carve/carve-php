<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

/**
 * What was found at each step on the way to the last path. The paths of a list of reports mostly start with the same steps,
 * so a walk down the next one goes on where it leaves the last one and does not start at the root.
 *
 * @internal
 * @template T
 */
final class PathTrail
{
    /**
     * @var list<T> What was found at each step, the root first.
     */
    private array $values;

    /**
     * @var list<int> Where the path of each step ends in `$path`.
     */
    private array $ends = [0];

    private string $path = '';

    /**
     * @param T $root What stands at the empty path.
     */
    public function __construct(mixed $root)
    {
        $this->values = [$root];
    }

    /**
     * The last step that `$path` goes through as well: what was found there, and where its path ends. The steps behind it
     * stay until `add()`, so a path that ends on the way does not lose them.
     *
     * @return array{T, int}
     */
    public function at(string $path): array
    {
        $last = $this->sharedWith($path);

        return [$this->values[$last], $this->ends[$last]];
    }

    /**
     * Adds the step of `$path` that ends at `$end`, behind the last step that both paths go through.
     *
     * @param string $path
     * @param int $end
     * @param T $value
     */
    public function add(string $path, int $end, mixed $value): void
    {
        if ($path !== $this->path) {
            $kept = $this->sharedWith($path) + 1;
            for ($gone = count($this->ends) - $kept; $gone > 0; $gone--) {
                array_pop($this->ends);
                array_pop($this->values);
            }
            $this->path = $path;
        }
        $this->values[] = $value;
        $this->ends[] = $end;
    }

    private function sharedWith(string $path): int
    {
        $length = min(strlen($path), strlen($this->path));
        $common = strspn(substr($path, 0, $length) ^ substr($this->path, 0, $length), "\0");
        [$low, $high] = [0, count($this->ends) - 1];
        while ($low < $high) {
            $middle = intdiv($low + $high + 1, 2);
            if ($this->ends[$middle] <= $common) {
                $low = $middle;
            } else {
                $high = $middle - 1;
            }
        }
        $end = $this->ends[$low];

        // An index can start with the digits of another one.
        return $low > 0 && $end < strlen($path) && $path[$end] !== '/' ? $low - 1 : $low;
    }
}
