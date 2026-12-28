<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Resolve;

use MarkupCarve\Carve\Ast\NodeType;

/**
 * Intervals of the pre-order for the passes that read the body first and each note later through its number. A
 * definition of an included file stands where the include does, in the body or in another note, and is read in neither.
 *
 * @internal
 */
final readonly class BodyNoteRanges
{
    /**
     * The interval of each footnote definition, by its place among them.
     *
     * @var list<array{0: int, 1: int}>
     */
    private array $definitions;

    /**
     * The place of the first definition inside another one, by the index of the outer one.
     *
     * @var array<int, int>
     */
    private array $nested;

    /**
     * @param array<int, \MarkupCarve\Carve\Node> $nodes
     * @param array<int, int> $end
     */
    public function __construct(array $nodes, array $end)
    {
        $definitions = $nested = [];
        $outer = $to = -1;
        foreach ($nodes as $at => $node) {
            if ($node->kind === NodeType::Footnote) {
                if ($at < $to) {
                    $nested[$outer] = count($definitions);
                }
                $definitions[] = [$at, $end[$at]];
                [$outer, $to] = [$at, $end[$at]];
            }
        }
        $this->definitions = $definitions;
        $this->nested = $nested;
    }

    /**
     * The intervals of the content of the note at `$at`, without the definitions that the includes in it bring.
     *
     * @return list<array{0: int, 1: int}>
     */
    public function ofNote(int $at, int $to): array
    {
        if (!isset($this->nested[$at])) {
            return [[$at + 1, $to]];
        }
        $out = [];
        $from = $at + 1;
        for ($i = $this->nested[$at]; isset($this->definitions[$i]) && $this->definitions[$i][0] < $to; $i++) {
            [$start, $last] = $this->definitions[$i];
            if ($from < $start) {
                $out[] = [$from, $start];
            }
            $from = max($from, $last);
        }
        if ($from < $to) {
            $out[] = [$from, $to];
        }

        return $out;
    }

    /**
     * The body's intervals with every included file's footnote definitions removed.
     *
     * @param array<array{0: int, 1: int}> $body
     *
     * @return array<array{0: int, 1: int}>
     */
    public function withoutDefinitions(array $body): array
    {
        $definitions = $this->definitions;
        $out = [];
        $next = 0;
        foreach ($body as [$from, $to]) {
            while (isset($definitions[$next]) && $definitions[$next][1] <= $from) {
                $next++;
            }
            for ($i = $next; isset($definitions[$i]) && $definitions[$i][0] < $to; $i++) {
                [$at, $last] = $definitions[$i];
                if ($from < $at) {
                    $out[] = [$from, $at];
                }
                $from = max($from, $last);
            }
            if ($from < $to) {
                $out[] = [$from, $to];
            }
        }

        return $out;
    }
}
