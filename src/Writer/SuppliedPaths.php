<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use Closure;

/**
 * The paths in the supplied tree of the paths in a copy of it.
 *
 * @internal
 */
final class SuppliedPaths
{
    /**
     * The supplied path of a step is the string here and what the path has behind the offset. A string for each step would
     * take memory that grows with the square of the depth.
     *
     * @var \MarkupCarve\Carve\Writer\PathTrail<array{string, int}>
     */
    private readonly PathTrail $trail;

    /**
     * @param \Closure(string, string, string): (string|null) $replacement The supplied path of a step that has another one
     *   there, by the supplied path of its parent, the path of its parent, and the step.
     */
    public function __construct(private readonly Closure $replacement)
    {
        $this->trail = new PathTrail(['', 0]);
    }

    public function of(string $path): string
    {
        [[$base, $start], $end] = $this->trail->at($path);
        $supplied = $base . substr($path, $start, $end - $start);
        foreach ($end === strlen($path) ? [] : explode('/', substr($path, $end + 1)) as $step) {
            $replaced = ($this->replacement)($supplied, substr($path, 0, $end), $step);
            $end += 1 + strlen($step);
            if ($replaced === null) {
                $supplied .= '/' . $step;
            } else {
                $supplied = $replaced;
                [$base, $start] = [$replaced, $end];
            }
            $this->trail->add($path, $end, [$base, $start]);
        }

        return $supplied;
    }
}
