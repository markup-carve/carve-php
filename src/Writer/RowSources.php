<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

/**
 * Puts new source lines in the place of table rows.
 *
 * @internal
 */
final readonly class RowSources
{
    private RowPlaces $places;

    public function __construct(private string $source)
    {
        $this->places = new RowPlaces($source);
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Writer\FormTable> $read The tables of the source, with positions.
     * @param array<int, array<int, \MarkupCarve\Carve\Writer\RepairedRow>> $rows The new rows by table and index.
     *
     * @return array{string, array<int, array<int, \MarkupCarve\Carve\Writer\RepairedRow>>} The source with the new rows,
     *   and the rows that have a place in it.
     */
    public function with(array $read, array $rows): array
    {
        $parts = [];
        $from = 0;
        ksort($rows);
        foreach ($rows as $at => $table) {
            $places = $this->places->of($read[$at]);
            ksort($table);
            foreach ($table as $index => $row) {
                [$start, $end] = $places[$index] ?? [-1, -1];
                if ($start < $from) {
                    unset($rows[$at][$index]);

                    continue;
                }
                $parts[] = substr($this->source, $from, $start - $from);
                $parts[] = isset($row->lines[1]) ? implode("\n" . $this->places->prefix($start), $row->lines) : $row->lines[0];
                $from = $end;
            }
        }

        return [implode('', $parts) . substr($this->source, $from), array_filter($rows)];
    }
}
