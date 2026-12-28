<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node\TableCell;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Json\TreeEquality;

/**
 * Where the cells of a table row stand in a source that joins some of them. A cell that joins others holds the pipes
 * between them.
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 *
 * @internal
 */
final readonly class JoinedPlaces
{
    /**
     * @var array<string, true>
     */
    private const UNWRITTEN = ['metadata' => true, 'data' => true];

    private ReadonlyInput $input;

    public function __construct()
    {
        $this->input = new ReadonlyInput(kinds: true, positions: false, nodeIds: false);
    }

    /**
     * @param \MarkupCarve\Carve\Writer\RowLayout $layout
     * @param \MarkupCarve\Carve\Writer\HeldRow $row
     * @param \MarkupCarve\Carve\Writer\HeldRow $read Its row in the source.
     *
     * @return array<int, int|null>|null The place in `$read` of each cell of `$row`, null for one that another cell took
     *   in. No list where the source joins no cells, or where the pipes do not add up, as beside a cell that lost one.
     */
    public function of(RowLayout $layout, HeldRow $row, HeldRow $read): ?array
    {
        if (count($read->cells) >= $layout->width) {
            return null;
        }
        // A mark that only a count gives holds no pipe.
        $own = array_fill(0, $layout->width, 0);
        foreach ($layout->places as $at => $place) {
            $own[$place] = $this->pipesIn($row->cells[$at]);
        }
        $found = [];
        $place = 0;
        foreach (array_values($read->cells) as $at => $cell) {
            if ($place === $layout->width) {
                return null;
            }
            $found[$place] = $at;
            $pipes = $this->pipesIn($cell) - $own[$place++];
            while ($pipes > 0 && $place < $layout->width) {
                $pipes -= 1 + $own[$place++];
            }
            if ($pipes !== 0) {
                return null;
            }
        }

        return $place === $layout->width
            ? array_map(static fn (int $written): ?int => $found[$written] ?? null, $layout->places) : null;
    }

    private function pipesIn(TableCell $cell): int
    {
        return $this->pipes($this->input->subtree($cell));
    }

    /**
     * The pipes of the fields that a source spells: none of what it leaves out or a resolved reference adds.
     *
     * @param array<DecodedValue> $fields
     */
    private function pipes(array $fields): int
    {
        $type = $fields['type'] ?? null;
        $count = 0;
        foreach ($fields as $name => $value) {
            if (
                $type instanceof NodeType
                && (isset(self::UNWRITTEN[$name]) || TreeEquality::skipped($type->value, (string)$name, isset($fields['key'])))
            ) {
                continue;
            }
            $count += is_string($value) ? substr_count($value, '|') : (is_array($value) ? $this->pipes($value) : 0);
        }

        return $count;
    }
}
