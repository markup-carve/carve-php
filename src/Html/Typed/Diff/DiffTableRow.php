<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed\Diff;

use Closure;

/**
 * The HTML of one table row.
 *
 * @internal
 */
final readonly class DiffTableRow
{
    /**
     * @param string $html
     * @param string $open The opening tag.
     * @param list<string> $cells
     */
    public function __construct(public string $html, public string $open, public array $cells)
    {
    }

    /**
     * The row with each of its cells written by `$write`.
     *
     * @param \Closure(string): string $write
     */
    public function map(Closure $write): string
    {
        return $this->with(implode('', array_map($write, $this->cells)));
    }

    public function with(string $cells): string
    {
        return $this->open . $cells . '</tr>';
    }
}
