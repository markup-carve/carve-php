<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

/**
 * carve-js#5935, carve#8604: the backticks of code glued to math or raw HTML join, so the import keeps 0.1's braced
 * comment between the two runs. Two code spans stay together, as C2-W-112 rules.
 *
 * @internal
 */
final class JoinedRuns
{
    /**
     * @var array<string>
     */
    private const SLOTS = ['title', 'children', 'caption'];

    /**
     * The kinds whose backticks join the run of the kind before them.
     *
     * @var array<string, array<string, true>>
     */
    private const JOINS = [
        'math' => ['code' => true, 'raw_inline' => true],
        'code' => ['raw_inline' => true],
    ];

    /**
     * @param array<mixed> $nodes
     */
    public function separate(array &$nodes): void
    {
        $result = [];
        $before = '';
        foreach ($nodes as $node) {
            if (!is_array($node)) {
                $result[] = $node;
                $before = '';

                continue;
            }
            $type = is_string($node['type'] ?? null) ? $node['type'] : '';
            if (isset(self::JOINS[$before][$type])) {
                $result[] = ['type' => 'comment', 'form' => 'braced', 'value' => ''];
            }
            // A written attribute block already parts two runs; `dir` alone writes none.
            $before = ($node['attrs'] ?? []) === [] && !isset($node['lang']) ? $type : '';
            foreach (self::SLOTS as $slot) {
                if (is_array($node[$slot] ?? null)) {
                    $this->separateSlot($node[$slot]);
                }
            }
            $result[] = $node;
        }
        $nodes = $result;
    }

    /**
     * @param array<mixed> $slot A list of nodes, or the one node of a caption.
     */
    private function separateSlot(array &$slot): void
    {
        if (!isset($slot['type'])) {
            $this->separate($slot);

            return;
        }
        $single = [$slot];
        $this->separate($single);
        $slot = is_array($single[0]) ? $single[0] : $slot;
    }
}
