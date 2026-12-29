<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Writer\PathTrail;
use PHPUnit\Framework\TestCase;

/**
 * A walk down a path goes on behind the steps that it has in common with the last path.
 */
final class PathTrailTest extends TestCase
{
    public function testGoesOnWhereThePathLeavesTheLastOne(): void
    {
        $trail = new PathTrail('');

        self::assertSame(['/a', '/a/b', '/a/b/c'], $this->stepsOf($trail, '/a/b/c'));
        self::assertSame(['/a/b/d'], $this->stepsOf($trail, '/a/b/d'));
        self::assertSame(['/x'], $this->stepsOf($trail, '/x'));
        self::assertSame(['/a'], $this->stepsOf($trail, '/a'));
    }

    public function testAShorterPathKeepsTheStepsBehindIt(): void
    {
        $trail = new PathTrail('');
        $this->stepsOf($trail, '/a/b/c');

        self::assertSame([], $this->stepsOf($trail, '/a'));
        self::assertSame([], $this->stepsOf($trail, ''));
        self::assertSame([], $this->stepsOf($trail, '/a/b/c'));
        self::assertSame(['/a/b/c/d'], $this->stepsOf($trail, '/a/b/c/d'));
    }

    public function testAnIndexIsNotTheStartOfALongerOne(): void
    {
        $trail = new PathTrail('');
        $this->stepsOf($trail, '/a/1/b');

        self::assertSame(['/a/12', '/a/12/b'], $this->stepsOf($trail, '/a/12/b'));
        self::assertSame(['/a/1'], $this->stepsOf($trail, '/a/1'));
    }

    /**
     * @param \MarkupCarve\Carve\Writer\PathTrail<string> $trail
     * @param string $path
     *
     * @return list<string> The steps that the walk down `$path` had to add, each with the value of its own path.
     */
    private function stepsOf(PathTrail $trail, string $path): array
    {
        $steps = [];
        [$value, $end] = $trail->at($path);
        self::assertSame(substr($path, 0, $end), $value);
        foreach ($end === strlen($path) ? [] : explode('/', substr($path, $end + 1)) as $step) {
            $value .= '/' . $step;
            $trail->add($path, strlen($value), $value);
            $steps[] = $value;
        }

        return $steps;
    }
}
