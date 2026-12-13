<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use WeakMap;

/**
 * `LineEndBlanks::trimmed()` of the trees of the call. One format call trims the same immutable tree at several steps,
 * and the result depends on the tree and the table formats only.
 *
 * @phpstan-type TrimmedTree array{
 *     array<string, \MarkupCarve\Carve\Layout\SourceFormat>,
 *     \MarkupCarve\Carve\Ast\Node|null,
 *     array<string, array<int>>,
 * }
 *
 * @internal
 */
final class TrimmedTrees
{
    /**
     * @var int
     */
    private const PER_TREE = 4;

    /**
     * An unchanged tree is kept as null: a value holding its own key would keep the entry alive.
     *
     * @var \WeakMap<\MarkupCarve\Carve\Ast\Node, list<TrimmedTree>>
     */
    private WeakMap $trimmed;

    public function __construct()
    {
        $this->trimmed = new WeakMap();
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param array<string, \MarkupCarve\Carve\Layout\SourceFormat> $formats
     * @param array<string, array<int>> $removed
     *
     * @return \MarkupCarve\Carve\Ast\Node
     */
    public function of(Node $tree, array $formats = [], array &$removed = []): Node
    {
        foreach ($this->trimmed[$tree] ?? [] as [$knownFormats, $known, $knownRemoved]) {
            if ($knownFormats === $formats) {
                $removed = $knownRemoved;

                return $known ?? $tree;
            }
        }
        $trimmed = LineEndBlanks::trimmed($tree, $formats, $removed);
        $entries = $this->trimmed[$tree] ?? [];
        $entries[] = [$formats, $trimmed === $tree ? null : $trimmed, $removed];
        $this->trimmed[$tree] = array_slice($entries, -self::PER_TREE);

        return $trimmed;
    }
}
