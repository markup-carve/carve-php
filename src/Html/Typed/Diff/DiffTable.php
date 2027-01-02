<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed\Diff;

/**
 * The parts of a table in its HTML, found by the tree that wrote it.
 *
 * @internal
 */
final readonly class DiffTable
{
    /**
     * @param string $html
     * @param list<\MarkupCarve\Carve\Html\Typed\Diff\DiffTableGroup> $groups
     * @param int $end Where the closing tag of the table starts.
     */
    private function __construct(private string $html, public array $groups, private int $end)
    {
    }

    /**
     * Null where the parts are not those of the tree, as with raw HTML that ends a row or the table.
     *
     * @param string $html
     * @param list<array{string, list<int>}> $expected The element of each written group and the cells of each of its rows.
     */
    public static function of(string $html, array $expected): ?self
    {
        $read = (new DiffTableReader($html))->read();
        if ($read === null || count($read[0]) !== count($expected)) {
            return null;
        }
        $groups = [];
        foreach ($read[0] as $at => $group) {
            [$name, $counts] = $expected[$at];
            if ($group->name !== $name || count($group->rows) !== count($counts)) {
                return null;
            }
            $rows = [];
            foreach ($group->rows as $index => $row) {
                $exact = $row->cells !== null && count($row->cells) === $counts[$index];
                $rows[] = $exact ? $row : new DiffTableRow($row->html, $row->open, null);
            }
            $groups[] = new DiffTableGroup($name, $group->open, $group->from, $rows);
        }

        return new self($html, $groups, $read[1]);
    }

    /**
     * The start and the end of the content of a caption. That of a table stands before its cells, any other last in its
     * figure, on a line of its own.
     *
     * @return array{int, int}|null
     */
    public static function captionIn(string $html, bool $table): ?array
    {
        if ($table) {
            return self::caption($html);
        }
        $open = strrpos($html, "\n  <figcaption");
        $start = $open === false ? false : strpos($html, '>', $open);
        $end = strrpos($html, '</figcaption>');

        return $start === false || $end === false || $end < $start ? null : [$start + 1, $end];
    }

    /**
     * The start and the end of the content of the caption of a table in its HTML.
     *
     * @return array{int, int}|null
     */
    public static function caption(string $html): ?array
    {
        $open = strpos($html, '>');
        if ($open === false || !str_starts_with(substr($html, $open + 1, 11), "\n  <caption")) {
            return null;
        }
        $start = strpos($html, '>', $open + 1);
        // Raw HTML in a caption can hold `</caption>` too, but what follows it is no line of the table.
        $end = '~</caption>(?=\n(?: {2}<(?:colgroup|thead|tbody|tfoot)[ >]|</table>))~';

        return $start !== false && preg_match($end, $html, $found, PREG_OFFSET_CAPTURE, $start + 1)
            ? [$start + 1, $found[0][1]] : null;
    }

    /**
     * The table with other groups, each as `DiffTableGroup::write()` gives it.
     */
    public function with(string $groups): string
    {
        $head = substr($this->html, 0, $this->groups === [] ? $this->end : $this->groups[0]->from);

        return substr($head, 0, (int)strrpos($head, "\n") + 1) . $groups . substr($this->html, $this->end);
    }
}
