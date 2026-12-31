<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

/**
 * The backslashes behind the first text `^[` of one leaf block, and which of them the next trial leaves out.
 *
 * @internal
 */
final class NoteCaretLeaf
{
    /**
     * @var int The counts tried above the one that halving finds.
     */
    private const ABOVE = 4;

    /**
     * The offsets the trial leaves out.
     *
     * @var list<int>
     */
    private array $trial;

    /**
     * The offsets of the last trial that read back.
     *
     * @var list<int>
     */
    private array $settled = [];

    /**
     * The first carets known to read back bare, and the least count known not to, null before the trial of all.
     */
    private int $low = 0;

    private ?int $high = null;

    /**
     * The counts above `$high` still to try, since a caret may need the next one bare too; null while halving.
     *
     * @var list<int>|null
     */
    private ?array $above = null;

    private bool $open = true;

    /**
     * What a bare form that read back left out; the trials behind it add only offsets in front of it.
     *
     * @var list<int>
     */
    private array $kept = [];

    /**
     * @param list<int> $carets The offsets of the backslash before each leading caret.
     * @param list<int> $all Those, and the ones before the brackets.
     * @param list<int>|null $closed Where an escaped `]` closes the note itself: what C2-W-125 case eight leaves out then.
     * @param list<int>|null $bare Every backslash of a leaf with an escaped note caret, which is tried first (C2-W-166).
     */
    public function __construct(
        private array $carets,
        private array $all,
        private ?array $closed,
        private ?array $bare = null,
    ) {
        $this->trial = $bare ?? $all;
    }

    public function isOpen(): bool
    {
        return $this->open;
    }

    /**
     * @return list<int>
     */
    public function dropped(): array
    {
        return $this->trial;
    }

    public function decide(bool $readsBack): void
    {
        if (!$this->open) {
            return;
        }
        if ($readsBack) {
            $this->settled = $this->trial;
        }
        if ($this->bare !== null) {
            $this->bare = null;
            if ($readsBack) {
                $this->keep($this->settled);
            }
            $this->open = $this->all !== [];
            $this->trial = [...$this->all, ...$this->kept];

            return;
        }
        if ($this->high === null && !$readsBack && $this->closed !== null && $this->trial !== [...$this->closed, ...$this->kept]) {
            $this->trial = [...$this->closed, ...$this->kept];

            return;
        }
        $next = match (true) {
            $this->high === null => $this->afterAll($readsBack),
            $this->above === null => $this->afterHalf($readsBack),
            default => $readsBack ? null : array_shift($this->above),
        };
        $this->open = $next !== null;
        $this->trial = $next === null ? $this->settled : [...array_slice($this->carets, 0, $next), ...$this->kept];
    }

    /**
     * @param list<int> $kept
     */
    private function keep(array $kept): void
    {
        $inFront = static fn (int $offset): bool => $offset < ($kept[0] ?? 0);
        $this->kept = $kept;
        $this->carets = array_values(array_filter($this->carets, $inFront));
        $this->all = array_values(array_filter($this->all, $inFront));
        $this->closed = $this->closed === null ? null : array_values(array_filter($this->closed, $inFront));
    }

    private function afterAll(bool $readsBack): ?int
    {
        $count = count($this->carets);
        $this->high = $count;
        if ($readsBack || $this->closed !== null || $count === 0) {
            return null;
        }
        if (count($this->trial) - count($this->kept) === $count) {
            return $this->half();
        }
        $this->high = $count + 1;

        return $count;
    }

    private function afterHalf(bool $readsBack): ?int
    {
        $count = count($this->trial) - count($this->kept);
        if ($readsBack) {
            $this->low = $count;
        } else {
            $this->high = $count;
        }

        return $this->half();
    }

    /**
     * The next count between the bounds, or the first above them.
     */
    private function half(): ?int
    {
        if ($this->high - $this->low > 1) {
            // Mostly only the last one needs its backslash.
            return $this->high === count($this->carets) ? $this->high - 1 : ($this->low + $this->high) >> 1;
        }
        $last = min($this->high + self::ABOVE, count($this->carets) - 1);
        $this->above = $last > $this->high ? range($last, $this->high + 1) : [];

        return array_shift($this->above);
    }

    /**
     * Keeps what read back when the rounds end.
     */
    public function settle(): void
    {
        $this->open = false;
        $this->trial = $this->settled;
    }
}
