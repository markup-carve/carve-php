<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed\Diff;

/**
 * The HTML of one row group of a table.
 *
 * @internal
 */
final readonly class DiffTableGroup
{
    /**
     * @param string $name
     * @param string $open The opening tag.
     * @param int $from
     * @param list<\MarkupCarve\Carve\Html\Typed\Diff\DiffTableRow> $rows
     */
    public function __construct(public string $name, public string $open, public int $from, public array $rows)
    {
    }

    /**
     * @param list<string> $rows
     */
    public function write(array $rows): string
    {
        return '  ' . $this->open . "\n"
            . implode('', array_map(static fn (string $row): string => '    ' . $row . "\n", $rows))
            . '  </' . $this->name . ">\n";
    }
}
