<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

/**
 * C2-W-088, C2-W-133: a group's Stage B pass reads only the group's blocks, whether it is the first written and the
 * document-wide scope of the write. Without a layout or an authored source, a later group with the same blocks and the
 * same first flag takes the earlier pass's lines, losses and charges instead of running again.
 *
 * Only small groups far below the parse limit are kept: the passes size their batches by the limit left, so a pass
 * whose work comes near it may run otherwise in another place.
 *
 * @internal
 */
final class GroupPassMemo
{
    /**
     * @var int The longest group source, in bytes, that is kept.
     */
    private const MAX_GROUP_BYTES = 1024;

    /**
     * @var int The headroom below the limit both the kept pass and its replay must leave.
     */
    private const HEADROOM = 2_000_000;

    /**
     * The kept passes by the outline their losses hold for: equal prints can have their text split in other places.
     *
     * @var array<string, array<string, \MarkupCarve\Carve\Writer\Check\GroupPassRecord>>
     */
    private array $records = [];

    /**
     * @param bool $enabled
     * @param bool $readsSources Whether the tree may hold core readings (`CoreSources`).
     * @param \MarkupCarve\Carve\Writer\Check\RoundGroupPasses|null $round The passes a lint round of this write takes.
     */
    public function __construct(
        private readonly bool $enabled,
        private readonly bool $readsSources,
        public readonly ?RoundGroupPasses $round = null,
    ) {
    }

    /**
     * The key of a group's pass, or null where it is not kept.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param bool $first Whether the group is written first.
     * @param int $index The index of the group's first block.
     * @param int $bytes The length of the group's bare form.
     */
    public function key(array $group, bool $first, int $index, int $bytes): ?string
    {
        if (!$this->enabled || $bytes > self::MAX_GROUP_BYTES) {
            return null;
        }
        $key = ($first ? 'f' : 'n') . ($index === 0 ? '0' : '1');
        foreach ($group as $node) {
            $key .= "\0" . $node->print() . ($this->readsSources ? $this->suppliedKinds($node) : '');
        }

        return $key;
    }

    /**
     * The supplied kinds of the core readings in `$node`, which its print leaves out and the form of a pair depends on.
     */
    private function suppliedKinds(Node $node): string
    {
        // Each node adds its separator, so that the place of a reading counts.
        $out = "\0" . implode(' ', $node->suppliedKinds() ?? []);
        foreach ($node->slotLists() as $list) {
            foreach ($list as $child) {
                $out .= $this->suppliedKinds($child);
            }
        }

        return $out;
    }

    /**
     * Gives `w` the result of the kept pass of `key`; false where none is kept or its charges would leave too little.
     *
     * @param string|null $key
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     */
    public function replay(?string $key, WriterState $w, array $group): bool
    {
        $records = $this->records[$key ?? ''] ?? [];
        $shape = $records === [] || isset($records['']) ? null : new GroupShape($group);
        $record = $records[$shape->outline ?? ''] ?? null;
        if ($record === null || !self::roomy($w->shared->chars + $record->chars, $w->shared->rewritten + $record->rewritten, $w)) {
            return false;
        }
        if ($shape !== null) {
            foreach ($record->losses as [$place, $field]) {
                $w->lose($shape->node($place), $field);
            }
        }
        $w->lines = $record->lines;
        $w->blankFirst = $record->blankFirst;
        $w->shared->chars += $record->chars;
        $w->shared->rewritten += $record->rewritten;

        return true;
    }

    /**
     * Keeps the pass `w` just ran from the charges `chars` and `rewritten`, where it refused nothing and every loss is a
     * node of the group.
     *
     * @param string|null $key
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param int $chars
     * @param int $rewritten
     */
    public function record(?string $key, WriterState $w, array $group, int $chars, int $rewritten): void
    {
        if (
            $key === null || count($w->lost) !== count($w->lossLog) || $w->refused() || $w->exhausted()
            || !self::roomy($w->shared->chars, $w->shared->rewritten, $w)
        ) {
            return;
        }
        $shape = $w->lossLog === [] ? null : new GroupShape($group);
        $losses = $shape === null ? [] : $shape->places($w->lossLog);
        if ($losses === null) {
            return;
        }
        $this->records[$key][$shape->outline ?? ''] = new GroupPassRecord(
            $w->lines,
            $w->blankFirst,
            $losses,
            $w->shared->chars - $chars,
            $w->shared->rewritten - $rewritten,
        );
    }

    /**
     * Whether the charges stay so far below the parse limit that no pass sizes its work by the rest.
     */
    public static function roomy(int $chars, int $rewritten, WriterState $w): bool
    {
        return max($chars, $rewritten) + self::HEADROOM <= $w->shared->limit;
    }
}
