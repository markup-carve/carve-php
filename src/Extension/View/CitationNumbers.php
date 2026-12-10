<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension\View;

use function count;

/**
 * The numbers and generated ids of the cited keys (C2-X-058): the keys a directive defines take the first numbers in
 * source order, a cited pool entry the next one.
 *
 * @internal
 */
final class CitationNumbers
{
    /**
     * @var array<string, int>
     */
    public array $numbers = [];

    /**
     * The cited keys no directive defines, in order of first use.
     *
     * @var list<string>
     */
    public array $order = [];

    /**
     * @var array<string, string>
     */
    public array $refIds = [];

    /**
     * The ids of the uses of each key, for the back-links of its list item.
     *
     * @var array<string, list<string>>
     */
    public array $useIds = [];

    /**
     * @var array<string, true>
     */
    private array $sourceKeys = [];

    public function __construct(private readonly IdPool $ids)
    {
    }

    public function defined(string $key): void
    {
        $this->sourceKeys[$key] = true;
        if (!isset($this->numbers[$key])) {
            $this->number($key);
        }
    }

    public function cited(string $key): void
    {
        if (!isset($this->numbers[$key])) {
            $this->number($key);
            $this->order[] = $key;
        }
    }

    /**
     * A fresh id for the next use of `$key`.
     */
    public function useId(string $key): string
    {
        $id = $this->ids->fresh('cite-' . $key . '-' . (count($this->useIds[$key] ?? []) + 1));
        $this->useIds[$key][] = $id;

        return $id;
    }

    /**
     * The cited keys no directive defines.
     *
     * @return list<string>
     */
    public function pooled(): array
    {
        return array_values(array_filter($this->order, fn (string $key): bool => !isset($this->sourceKeys[$key])));
    }

    private function number(string $key): void
    {
        $this->numbers[$key] = count($this->numbers) + 1;
        $this->refIds[$key] = $this->ids->fresh('ref-' . $key);
    }
}
