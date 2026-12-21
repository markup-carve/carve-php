<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

/**
 * C2-W-151. Index each affected list once. Beyond its last removed text every
 * remaining index moves by the same number of slots.
 *
 * @internal
 */
final class SuppliedLossPaths
{
    /**
     * @var array<string, list<int>>
     */
    private array $original = [];

    /**
     * @var array<string, int>
     */
    private array $shift = [];

    /**
     * @param array<string, array<int>> $removed
     */
    public function __construct(array $removed)
    {
        foreach ($removed as $path => $indices) {
            if ($indices === []) {
                continue;
            }
            $gone = array_fill_keys($indices, true);
            $last = max($indices);
            $this->shift[$path] = count($gone);
            for ($at = 0; $at < $last; $at++) {
                if (!isset($gone[$at])) {
                    $this->original[$path][] = $at;
                }
            }
        }
    }

    public function of(string $path): string
    {
        $supplied = '';
        foreach ($path === '' ? [] : explode('/', substr($path, 1)) as $step) {
            if (isset($this->shift[$supplied]) && ctype_digit($step)) {
                $index = (int)$step;
                $step = (string)($this->original[$supplied][$index] ?? $index + $this->shift[$supplied]);
            }
            $supplied .= '/' . $step;
        }

        return $supplied;
    }
}
