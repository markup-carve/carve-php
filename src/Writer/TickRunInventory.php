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
     * C2-W-125 case six: a text tick glued behind a verbatim closer always takes a backslash.
     *
     * @param int $at
     * @param int $length
     * @param array<int, array{string, int}> $owned
     */
    private function gluedTick(int $at, int $length, array $owned): bool
    {
        if (isset($this->owners[$at]) || array_key_last($owned) !== $at + $length - 1) {
            return false;
        }
        $first = array_key_first($owned);
        if (!is_int($first)) {
            return false;
        }
        $this->escaped[$first] = true;
        $this->gluedSeen = true;

        return true;
    }
}
