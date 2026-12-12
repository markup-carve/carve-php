<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

/**
 * Finds tick runs and their text owners before repair planning.
 *
 * @internal
 */
final class TickRunInventory
{
    /**
     * @var list<array{int, int}>
     */
    public array $runs = [];

    /**
     * @var list<int>
     */
    public array $firsts = [];

    /**
     * @var array<int, true>
     */
    public array $escaped;

    public bool $gluedSeen = false;

    public bool $prefixGluedSeen = false;

    /**
     * @param string $flat
     * @param array<int, array{string, int}> $owners
     * @param array<int, true> $forced
     */
    public function __construct(private readonly string $flat, private readonly array $owners, array $forced)
    {
        $this->escaped = $forced;
    }

    public function scan(): bool
    {
        preg_match_all('/`+/', $this->flat, $matches, PREG_OFFSET_CAPTURE);
        foreach ($matches[0] as [$run, $at]) {
            $length = strlen($run);
            $this->runs[] = [$at, $length];
            $owned = $this->ownedTicks($at, $length);
            if ($owned !== [] && count($owned) < $length && !$this->gluedTick($at, $length, $owned)) {
                return false;
            }
            foreach ($owned as $k => [$path]) {
                if ($k === $at || !isset($this->owners[$k - 1]) || $path !== $this->owners[$k - 1][0]) {
                    $this->firsts[] = $k;
                }
            }
        }

        return true;
    }

    /**
     * @return array<int, array{string, int}>
     */
    private function ownedTicks(int $at, int $length): array
    {
        $owned = [];
        for ($k = $at; $k < $at + $length; $k++) {
            if (isset($this->owners[$k])) {
                $owned[$k] = $this->owners[$k];
            }
        }

        return $owned;
    }

    /**
     * A text tick glued to a verbatim fence takes a backslash. The text may end at an opener or start behind a closer.
     *
     * @param int $at
     * @param int $length
     * @param non-empty-array<int, array{string, int}> $owned
     */
    private function gluedTick(int $at, int $length, array $owned): bool
    {
        $first = array_key_first($owned);
        $last = array_key_last($owned);
        if ($first === $at && $last === $at + count($owned) - 1) {
            // Text before the fixed opener must not lengthen its fence.
            $this->escaped[$last] = true;
            $this->prefixGluedSeen = true;
        } elseif ($last === $at + $length - 1) {
            // Text behind the fixed closer must not lengthen its fence.
            $this->escaped[$first] = true;
        } else {
            return false;
        }
        $this->gluedSeen = true;

        return true;
    }
}
