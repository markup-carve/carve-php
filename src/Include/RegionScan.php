<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Include;

use function is_array;

/**
 * C2-N-041: the markers of one file read in order, for one wanted region.
 *
 * @internal
 */
final class RegionScan
{
    /**
     * @var array<array{0: string, 1: int}>
     */
    private array $stack = [];

    /**
     * @var array<string, true>
     */
    private array $opened = [];

    /**
     * @var array{0: int, 1: int}|null
     */
    private ?array $range = null;

    public function __construct(private readonly string $wanted, private readonly bool $code)
    {
    }

    /**
     * The 0-based content lines of the wanted region, the first included and the last excluded.
     *
     * @param array<array{0: string, 1: int}> $lines
     *
     * @return \MarkupCarve\Carve\Include\RegionError|array{0: int, 1: int}
     */
    public function range(array $lines): RegionError|array
    {
        foreach ($lines as $index => [$line]) {
            $marker = Selection::marker($line, $this->code);
            if ($marker === 'invalid') {
                return RegionError::Malformed;
            }
            if (is_array($marker) && !$this->take($marker[0], $marker[1], $index)) {
                return RegionError::Malformed;
            }
        }

        return $this->stack === [] ? $this->range ?? RegionError::Missing : RegionError::Malformed;
    }

    private function take(bool $closing, string $name, int $index): bool
    {
        if (!$closing) {
            if ($name === '' || isset($this->opened[$name])) {
                return false;
            }
            $this->opened[$name] = true;
            $this->stack[] = [$name, $index];

            return true;
        }
        $open = array_pop($this->stack);
        if ($open === null || $name !== '' && $name !== $open[0]) {
            return false;
        }
        if ($open[0] === $this->wanted) {
            $this->range = [$open[1] + 1, $index];
        }

        return true;
    }
}
