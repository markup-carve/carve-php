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
     * @param list<string>|null $cells Null where raw HTML in a cell leaves open which tags are its own.
     */
    public function __construct(public string $html, public string $open, public ?array $cells)
    {
    }

    /**
     * The row with each of its cells written by `$write`.
     *
     * @param \Closure(string): string $write
     */
    public function map(Closure $write): string
    {
        if ($this->cells !== null) {
            return $this->with(implode('', array_map($write, $this->cells)));
        }

        return preg_replace_callback(
            '~<t[dh]\b[^>]*>.*?</t[dh]>~s',
            static fn (array $cell): string => $write($cell[0]),
            $this->html,
        ) ?? $this->html;
    }

    public function with(string $cells): string
    {
        return $this->open . $cells . '</tr>';
    }
}
