<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension\View;

use MarkupCarve\Carve\Ast\Generated\Heading;
use function count;
use function in_array;

/**
 * carve#6531: the numbers of the headings a section wraps (C2-H-026), by depth, not level.
 *
 * @internal
 */
final class SectionNumbering
{
    /**
     * @var list<int>
     */
    private array $levels = [];

    /**
     * @var array<int, int>
     */
    private array $numbers = [];

    /**
     * @var array<string, \MarkupCarve\Carve\Extension\View\SectionTarget>
     */
    private array $targets = [];

    private ViewEdit $edit;

    /**
     * @param int $minLevel
     * @param \MarkupCarve\Carve\Extension\View\HeadingTitles $titles
     * @param bool $withTitles Records the title of each numbered heading for its cross-references.
     */
    public function __construct(private readonly int $minLevel, private readonly HeadingTitles $titles, private readonly bool $withTitles)
    {
        $this->edit = new ViewEdit();
    }

    /**
     * The number of the next top-level heading, or null for one that takes none.
     */
    public function next(Heading $heading): ?string
    {
        $level = $heading->level;
        if (in_array('unnumbered', $heading->attrs->classes ?? [], true) || $level < $this->minLevel) {
            return null;
        }
        $closed = null;
        while ($this->levels !== [] && end($this->levels) > $level) {
            array_pop($this->levels);
            $closed = array_pop($this->numbers);
        }
        if ($this->levels !== [] && end($this->levels) === $level) {
            $this->numbers[count($this->numbers) - 1]++;
        } else {
            $this->levels[] = $level;
            $this->numbers[] = $closed === null ? 1 : $closed + 1;
        }
        $number = implode('.', $this->numbers);
        $id = $this->edit->headingId($heading);
        if ($id !== null && !isset($this->targets[$id])) {
            $this->targets[$id] = new SectionTarget($number, $this->withTitles ? $this->titles->titleOf($heading, $id) : []);
        }

        return $number;
    }

    /**
     * @return array<string, \MarkupCarve\Carve\Extension\View\SectionTarget>
     */
    public function targets(): array
    {
        return $this->targets;
    }
}
