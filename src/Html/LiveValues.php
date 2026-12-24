<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html;

use function count;

/**
 * Pairs the values of one live attribute (`id`, `href`, ...) in a diff with those of the full after render.
 *
 * @internal
 */
final readonly class LiveValues
{
    /**
     * @param array<int, string> $expected The values of the full render.
     */
    public function __construct(private array $expected)
    {
    }

    /**
     * The values the diff writes, in its order. The full render may hold the same targets in another order, as when it
     * moves a note reference out of a link: a value both hold then stays, and only the others are paired by place.
     *
     * @param array<int, string> $actual
     *
     * @return array<int, string>
     */
    public function over(array $actual): array
    {
        if (count($this->expected) !== count($actual)) {
            return $actual;
        }
        if (array_map($this->stem(...), $this->expected) === array_map($this->stem(...), $actual)) {
            return $this->expected;
        }
        $free = $this->without($this->expected, $actual);
        foreach (array_keys($this->without($actual, $this->expected)) as $at) {
            $actual[$at] = array_shift($free) ?? $actual[$at];
        }

        return $actual;
    }

    /**
     * The values beyond those the other list holds as often, by their place.
     *
     * @param array<int, string> $values
     * @param array<int, string> $others
     *
     * @return array<int, string>
     */
    private function without(array $values, array $others): array
    {
        $held = array_count_values($others);
        foreach ($values as $at => $value) {
            if (($held[$value] ?? 0) > 0) {
                $held[$value]--;
                unset($values[$at]);
            }
        }

        return $values;
    }

    /**
     * A target without the numbers that keep it apart from another of its name.
     */
    private function stem(string $value): string
    {
        return rtrim($value, '-0123456789');
    }
}
