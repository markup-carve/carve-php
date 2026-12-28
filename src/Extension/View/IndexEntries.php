<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension\View;

use function count;

/**
 * The index terms of one view by slug.
 *
 * @internal
 */
final class IndexEntries
{
    /**
     * @var array<string, \MarkupCarve\Carve\Extension\View\IndexEntry>
     */
    private array $entries = [];

    public function isEmpty(): bool
    {
        return $this->entries === [];
    }

    public function uses(string $slug): int
    {
        return isset($this->entries[$slug]) ? count($this->entries[$slug]->ids) : 0;
    }

    /**
     * @param string $slug
     * @param string $id
     * @param list<\MarkupCarve\Carve\Ast\InlineContent> $display The display of a first use; ignored for later uses.
     *
     * @return void
     */
    public function add(string $slug, string $id, array $display): void
    {
        $this->entries[$slug] ??= new IndexEntry($display);
        $this->entries[$slug]->ids[] = $id;
    }

    /**
     * The entries in ascending code point order of their slugs, independent of the locale, so every implementation
     * sorts alike.
     *
     * @return list<\MarkupCarve\Carve\Extension\View\IndexEntry>
     */
    public function sorted(): array
    {
        $slugs = array_map('strval', array_keys($this->entries));
        usort($slugs, $this->byCodePoint(...));

        return array_map(fn (string $slug): IndexEntry => $this->entries[$slug], $slugs);
    }

    /**
     * What the entries show, one after the other.
     *
     * @return list<\MarkupCarve\Carve\Ast\InlineContent>
     */
    public function shown(): array
    {
        $shown = [];
        foreach ($this->entries as $entry) {
            array_push($shown, ...$entry->display);
        }

        return $shown;
    }

    private function byCodePoint(string $a, string $b): int
    {
        $left = mb_str_split($a, 1, 'UTF-8');
        $right = mb_str_split($b, 1, 'UTF-8');
        $count = min(count($left), count($right));
        for ($at = 0; $at < $count; $at++) {
            $difference = mb_ord($left[$at], 'UTF-8') - mb_ord($right[$at], 'UTF-8');
            if ($difference !== 0) {
                return $difference;
            }
        }

        return count($left) - count($right);
    }
}
