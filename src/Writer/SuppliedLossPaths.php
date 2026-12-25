<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\RecordCode;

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

    /**
     * The losses of the trimmed tree at their paths in the supplied one.
     *
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $losses
     *
     * @return array<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    public function losses(array $losses): array
    {
        foreach ($losses as $at => $entry) {
            $path = $entry->path === null ? null : $this->of($entry->path);
            if ($path !== $entry->path) {
                $losses[$at] = new Diagnostic(
                    new RecordCode($entry->code->value),
                    $entry->severity,
                    $entry->channel,
                    $entry->message,
                    $path,
                );
            }
        }

        return $losses;
    }
}
