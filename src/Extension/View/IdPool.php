<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension\View;

/**
 * The ids a view takes, from which a transform draws fresh generated ids (C2-X-055).
 *
 * @internal
 */
final class IdPool
{
    /**
     * @param array<string, true> $taken
     */
    public function __construct(private array $taken)
    {
    }

    /**
     * `$base`, or `$base-2`, `$base-3` and so on: the first that is not taken. Takes it.
     */
    public function fresh(string $base): string
    {
        $id = $base;
        for ($n = 2; isset($this->taken[$id]); $n++) {
            $id = $base . '-' . $n;
        }
        $this->taken[$id] = true;

        return $id;
    }
}
