<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Resolve;

/**
 * Reserves authored ids and assigns collision-free generated ids in encounter order.
 *
 * @internal
 */
final class GeneratedIds
{
    /**
     * @var array<string, true>
     */
    private array $taken;

    /**
     * @var array<string, int>
     */
    private array $suffix = [];

    /**
     * @param array<string, true> $taken
     */
    public function __construct(array $taken = [])
    {
        $this->taken = $taken;
    }

    public function contains(string $id): bool
    {
        return isset($this->taken[$id]);
    }

    public function reserve(string $id): void
    {
        $this->taken[$id] = true;
    }

    public function candidate(string $base): string
    {
        $next = $this->suffix[$base] ?? 2;
        $id = $base;
        while (isset($this->taken[$id])) {
            $id = $base . '-' . $next++;
        }

        return $id;
    }

    public function claim(string $base): string
    {
        $next = $this->suffix[$base] ?? 2;
        $id = $base;
        while (isset($this->taken[$id])) {
            $id = $base . '-' . $next++;
        }
        $this->suffix[$base] = $next;
        $this->taken[$id] = true;

        return $id;
    }

    /**
     * @return array<string, true>
     */
    public function all(): array
    {
        return $this->taken;
    }
}
