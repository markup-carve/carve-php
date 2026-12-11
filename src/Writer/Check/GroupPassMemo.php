<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

/**
 * C2-W-088, C2-W-133: a group's Stage B pass reads only the group's blocks, whether it is the first written and the
 * document-wide scope of the write. Without a layout or an authored source, a later group with the same blocks, the
 * same first flag and a pass that lost nothing takes the earlier pass's lines and charges instead of running again.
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
     * @var array<string, \MarkupCarve\Carve\Writer\Check\GroupPassRecord>
     */
    private array $records = [];

    public function __construct(private readonly bool $enabled)
    {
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
            $key .= "\0" . $node->print();
        }

        return $key;
    }

    /**
     * Gives `w` the result of the kept pass of `key`; false where none is kept or its charges would leave too little.
     */
    public function replay(?string $key, WriterState $w): bool
    {
        $record = $key === null ? null : $this->records[$key] ?? null;
        if ($record === null || !$this->roomy($w->shared->chars + $record->chars, $w->shared->rewritten + $record->rewritten, $w)) {
            return false;
        }
        $w->lines = $record->lines;
        $w->blankFirst = $record->blankFirst;
        $w->shared->chars += $record->chars;
        $w->shared->rewritten += $record->rewritten;

        return true;
    }

    /**
     * Keeps the pass `w` just ran from the charges `chars` and `rewritten`, where it lost and refused nothing.
     */
    public function record(?string $key, WriterState $w, int $chars, int $rewritten): void
    {
        if (
            $key === null || $w->lost !== [] || $w->lossLog !== [] || $w->refused() || $w->exhausted()
            || !$this->roomy($w->shared->chars, $w->shared->rewritten, $w)
        ) {
            return;
        }
        $this->records[$key] = new GroupPassRecord(
            $w->lines,
            $w->blankFirst,
            $w->shared->chars - $chars,
            $w->shared->rewritten - $rewritten,
        );
    }

    private function roomy(int $chars, int $rewritten, WriterState $w): bool
    {
        return max($chars, $rewritten) + self::HEADROOM <= $w->shared->limit;
    }
}
