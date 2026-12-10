<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Block;

use MarkupCarve\Carve\Attrs;
use function count;
use function is_int;

/**
 * Validated body-section declarations for a pipe table while its rows are still open.
 *
 * @internal
 */
final class TypedTableBodyPlan
{
    /**
     * @var list<array{rows: int, headers: int, columns: int|null}>|null
     */
    private ?array $sections = null;

    public function __construct(private ?Attrs $attrs, int $available)
    {
        $this->sections = $this->parse($available);
    }

    /**
     * @return list<array{rows: int, headers: int, columns: int|null}>|null
     */
    public function sections(): ?array
    {
        return $this->sections;
    }

    /**
     * @return array<int, true>
     */
    public function starts(int $head): array
    {
        $starts = [];
        foreach ($this->sections ?? [] as $index => $section) {
            if ($index > 0) {
                $starts[$head] = true;
            }
            $head += $section['rows'] + $section['headers'];
        }

        return $starts;
    }

    public function consume(): void
    {
        if ($this->sections === null || $this->attrs === null) {
            return;
        }
        foreach (['body-rows', 'body-header-rows', 'body-header-cols'] as $key) {
            $this->attrs->removeExact($key);
        }
    }

    /**
     * @return list<array{rows: int, headers: int, columns: int|null}>|null
     */
    private function parse(int $available): ?array
    {
        $value = $this->attrs?->exact('body-rows');
        if ($value === null) {
            return null;
        }
        $rows = $this->entries($value, false);
        $headersValue = $this->attrs->exact('body-header-rows');
        $columnsValue = $this->attrs->exact('body-header-cols');
        $headers = $headersValue === null ? array_fill(0, count($rows ?? []), 0) : $this->entries($headersValue, false);
        $columns = $columnsValue === null ? array_fill(0, count($rows ?? []), null)
            : $this->entries($columnsValue, true);
        if (
            $rows === null || $headers === null || $columns === null
            || count($rows) !== count($headers) || count($rows) !== count($columns)
        ) {
            return null;
        }
        $plan = [];
        $used = 0;
        foreach ($rows as $index => $count) {
            $header = $headers[$index];
            if (
                !is_int($count) || !is_int($header)
                || $count > $available - $used || $header > $available - $used - $count
            ) {
                return null;
            }
            $used += $count + $header;
            $plan[] = ['rows' => $count, 'headers' => $header, 'columns' => $columns[$index]];
        }

        return $used === $available ? $plan : null;
    }

    /**
     * @return list<int|null>|null
     */
    private function entries(string $value, bool $emptyAllowed): ?array
    {
        if (trim($value, " \t") === '' && !$emptyAllowed) {
            return [];
        }
        if ($value === '') {
            return [null];
        }
        $entries = [];
        foreach (explode(',', $value) as $raw) {
            $entry = trim($raw, " \t");
            if ($entry === '' && $emptyAllowed) {
                $entries[] = null;
            } elseif ($entry !== '' && ctype_digit($entry)) {
                $entries[] = (int)$entry;
            } else {
                return null;
            }
        }

        return $entries;
    }
}
