<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

/**
 * C2-W-088, C2-W-133: a group's Stage B pass reads only the group's blocks, whether it is the first written and the
 * document-wide scope of the write. A later group with the same blocks and the same first flag, and with the same layout
 * and authored source where the write has them, takes the earlier pass's lines, losses and charges instead of running
 * again.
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
     * The kept passes by the key of their place and the outline their losses hold for: equal prints can have their text
     * split in other places.
     *
     * @var array<string, array<string, \MarkupCarve\Carve\Writer\Check\GroupPassRecord>>
     */
    private array $records = [];

    /**
     * The kept pass of each bare form that one group has so far, null once another group had it. Only then a key is made.
     *
     * @var array<string, array{\MarkupCarve\Carve\Writer\Check\GroupPlace, string, \MarkupCarve\Carve\Writer\Check\GroupPassRecord}|null>
     */
    private array $single = [];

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
     * Whether the pass of a group whose bare form has `$bytes` bytes may be kept.
     */
    public function takes(int $bytes): bool
    {
        return $this->enabled && $bytes <= self::MAX_GROUP_BYTES;
    }

    /**
     * The place a group's pass is kept at, or null where it is not kept.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param bool $first Whether the group is written first.
     * @param int $index The index of the group's first block.
     * @param string $bare The bare form of the group.
     * @param \MarkupCarve\Carve\Writer\Check\GroupSource|null $source The layout and authored source of the group.
     */
    public function place(array $group, bool $first, int $index, string $bare, ?GroupSource $source): ?GroupPlace
    {
        return $this->takes(strlen($bare))
            ? new GroupPlace($group, ($first ? 'f' : 'n') . ($index === 0 ? '0' : '1'), $bare, $source, $this->readsSources) : null;
    }

    /**
     * Gives `w` the result of the kept pass of `place` and returns it; null where none is kept or its charges would leave
     * too little.
     *
     * @param \MarkupCarve\Carve\Writer\Check\GroupPlace|null $place
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     */
    public function replay(?GroupPlace $place, WriterState $w, array $group): ?GroupPassRecord
    {
        $records = $place === null ? [] : $this->kept($place);
        $shape = $records === [] || isset($records['']) ? null : new GroupShape($group);
        $record = $records[$shape->outline ?? ''] ?? null;
        if ($record === null || !$w->shared->roomy($record->chars, $record->rewritten)) {
            return null;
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
        $w->lintChecked = $record->lintChecked;
        $w->plainKept = $record->plainKept;

        return $record;
    }

    /**
     * The kept passes of the place, by outline.
     *
     * @return array<string, \MarkupCarve\Carve\Writer\Check\GroupPassRecord>
     */
    private function kept(GroupPlace $place): array
    {
        if (!array_key_exists($place->bare, $this->single)) {
            return [];
        }
        if ($this->single[$place->bare] !== null) {
            [$other, $outline, $record] = $this->single[$place->bare];
            $this->single[$place->bare] = null;
            $this->keep($other, $outline, $record);
        }

        return $this->records[$place->key() ?? ''] ?? [];
    }

    private function keep(GroupPlace $place, string $outline, GroupPassRecord $record): void
    {
        $key = $place->key();
        if ($key !== null) {
            $this->records[$key][$outline] = $record;
        }
    }

    /**
     * Keeps the pass `w` just ran from the charges `chars` and `rewritten`, where it refused nothing and every loss is a
     * node of the group.
     *
     * @param \MarkupCarve\Carve\Writer\Check\GroupPlace|null $place
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param int $chars
     * @param int $rewritten
     * @param list<string>|null $authored
     */
    public function record(?GroupPlace $place, WriterState $w, array $group, int $chars, int $rewritten, ?array $authored): void
    {
        if (
            $place === null || count($w->lost) !== count($w->lossLog) || $w->refused() || $w->exhausted()
            || !$w->shared->roomy()
        ) {
            return;
        }
        $shape = $w->lossLog === [] ? null : new GroupShape($group);
        $losses = $shape === null ? [] : $shape->places($w->lossLog);
        if ($losses === null) {
            return;
        }
        $outline = $shape->outline ?? '';
        $record = new GroupPassRecord(
            $w->lines,
            $w->blankFirst,
            $losses,
            $w->shared->chars - $chars,
            $w->shared->rewritten - $rewritten,
            $w->lintChecked,
            $w->plainKept,
            $authored,
        );
        if (array_key_exists($place->bare, $this->single)) {
            $this->keep($place, $outline, $record);
        } else {
            $this->single[$place->bare] = [$place, $outline, $record];
        }
    }
}
