<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Lint;

/**
 * The brackets from an open note on, while a text behind them is read part by part. The kinds are kept for the innermost
 * ones only.
 *
 * @internal
 */
final class OuterBrackets
{
    private bool $closed = false;

    /**
     * @param int $below How many brackets stand below those with a kind.
     * @param string $kinds The values of the kinds, one byte each.
     */
    public function __construct(private int $below, private string $kinds)
    {
    }

    /**
     * Whether the note closed.
     */
    public function isClosed(): bool
    {
        return $this->closed;
    }

    public function count(): int
    {
        return $this->below + strlen($this->kinds);
    }

    /**
     * Takes the kinds of the innermost brackets off, at most so many.
     */
    public function take(int $most): string
    {
        $kept = max(0, strlen($this->kinds) - $most);
        $taken = substr($this->kinds, $kept);
        $this->kinds = substr($this->kinds, 0, $kept);

        return $taken;
    }

    /**
     * Notes that text stands in the innermost bracket left, so that it is no blank pair.
     */
    public function fill(): void
    {
        $last = strlen($this->kinds) - 1;
        if ($last >= 0 && $this->kinds[$last] === BracketKind::Blank->value) {
            $this->kinds[$last] = BracketKind::Pair->value;
        }
    }

    /**
     * @param int $closed How many `]` of a part are left for the brackets that were not taken off; negative where some of
     * those taken off stay open.
     * @param string $open The kinds of the brackets that are open at its end above them.
     */
    public function follow(int $closed, string $open): void
    {
        $this->closed = $closed >= $this->count();
        $kept = strlen($this->kinds) - max(0, $closed);
        $this->below += min(0, $kept);
        if ($closed > 0) {
            $this->kinds = substr($this->kinds, 0, max(0, $kept));
        }
        $this->kinds .= $open;
    }
}
