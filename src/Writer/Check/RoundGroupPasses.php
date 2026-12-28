<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use MarkupCarve\Carve\Ast\Node as AstNode;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Writer\NodeRead;
use MarkupCarve\Carve\Writer\ReadbackScope;

/**
 * The lossless Stage B passes of one write of a supplied tree. The lint round (C2-W-146) passes the read-back of that
 * write again; a group that did not change takes the lines and charges of its first pass.
 *
 * Unlike `GroupPassMemo` this compares two trees, so a match also needs the same bare spelling: a print leaves out the
 * derived fields and has the span marks of C2-W-145 in place of the counts.
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 * @internal
 */
final class RoundGroupPasses
{
    /**
     * @var int The longest bare form, in bytes, of a group whose pass is kept.
     */
    private const MAX_GROUP_BYTES = 65_536;

    /**
     * @var int What the kept passes may hold together, in bytes; further groups are passed again.
     */
    private const MAX_BYTES = 4_194_304;

    /**
     * @var int What a line takes besides its bytes.
     */
    private const LINE_BYTES = 48;

    private int $bytes = 0;

    /**
     * @var array<string, \MarkupCarve\Carve\Writer\Check\GroupPassRecord>
     */
    private array $records = [];

    // The steps of the first write also read what a pass leaves in its state, so only the round replays.
    public bool $inRound = false;

    private ?ReadbackScope $scope = null;

    public function __construct(private readonly NodeRead $nodeRead)
    {
    }

    /**
     * These passes for a write with the document scope, without the ones of another scope. One write has the same options
     * in all its passes.
     */
    public function in(ReadbackScope $scope): self
    {
        if ($this->scope != $scope) {
            $this->records = [];
            $this->bytes = 0;
            $this->scope = $scope;
        }

        return $this;
    }

    /**
     * The key of a group's pass, or null where it is not kept or equal keys do not prove equal passes.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param bool $first Whether the group is written first.
     * @param int $index The index of the group's first block.
     * @param string $bare The bare form of the group.
     */
    public function key(array $group, bool $first, int $index, string $bare): ?string
    {
        if (strlen($bare) > self::MAX_GROUP_BYTES || !$this->wholeTexts($group)) {
            return null;
        }
        $key = ($first ? 'f' : 'n') . ($index === 0 ? '0' : '1') . hash('xxh128', $bare);
        foreach ($group as $node) {
            $key .= $node->print();
        }

        return $key;
    }

    public function replay(?string $key, WriterState $w): bool
    {
        $record = $this->inRound ? $this->records[$key ?? ''] ?? null : null;
        if ($record === null || !$w->shared->roomy($record->chars, $record->rewritten)) {
            return false;
        }
        $w->lines = $record->lines;
        $w->blankFirst = $record->blankFirst;
        $w->shared->chars += $record->chars;
        $w->shared->rewritten += $record->rewritten;
        $w->plainKept = $record->plainKept;

        return true;
    }

    /**
     * Keeps the pass `w` just ran from the charges `chars` and `rewritten`, where it checked the lint escapes and lost
     * and refused nothing.
     */
    public function record(?string $key, WriterState $w, int $chars, int $rewritten): void
    {
        if (
            $key === null || !$w->lintChecked || $w->lost !== [] || $w->lossLog !== [] || $w->refused() || $w->exhausted()
            || !$w->shared->roomy()
        ) {
            return;
        }
        $bytes = strlen($key) + count($w->lines) * self::LINE_BYTES + array_sum(array_map(strlen(...), $w->lines));
        if ($this->bytes + $bytes > self::MAX_BYTES) {
            return;
        }
        $this->bytes += $bytes;
        $this->records[$key] = new GroupPassRecord(
            $w->lines,
            $w->blankFirst,
            [],
            $w->shared->chars - $chars,
            $w->shared->rewritten - $rewritten,
            true,
            $w->plainKept,
            null,
        );
    }

    /**
     * A pass places escapes by text node, and a print joins adjacent texts and leaves out segments. The nodes are walked
     * without their views, which would keep every group of a long document in memory.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     */
    private function wholeTexts(array $group): bool
    {
        $pending = [];
        foreach ($group as $node) {
            $read = $node->readonly();
            if ($read === null) {
                return false;
            }
            $pending[] = $read;
        }
        while (($node = array_pop($pending)) !== null) {
            foreach ($this->nodeRead->walkedValues($node) as $slot) {
                if (!$this->wholeSlot(is_array($slot) ? $slot : [$slot], $pending)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * @param array<DecodedValue> $slot
     * @param list<\MarkupCarve\Carve\Ast\Node> $pending Takes the nodes of the slot.
     */
    private function wholeSlot(array $slot, array &$pending): bool
    {
        $afterText = false;
        foreach ($slot as $child) {
            if (!$child instanceof AstNode) {
                return false;
            }
            $text = $child instanceof Text;
            if ($text && ($afterText || $child->segments !== null)) {
                return false;
            }
            $afterText = $text;
            $pending[] = $child;
        }

        return true;
    }
}
