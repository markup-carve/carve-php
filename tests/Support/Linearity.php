<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Support;

use Closure;

/**
 * Measures how much faster than linear a piece of work grows, robust to a loaded runner.
 *
 * The large input is timed against the small input run `$factor` times back to back: the
 * same number of bytes through a path that is linear by construction, measured in the same
 * rounds, so load and clock speed cancel out. Process CPU time leaves out time the runner
 * spends on other processes. Linear work gives about 1, quadratic work
 * about `$factor`.
 */
final class Linearity
{
    /**
     * Excess growth above which a check fails. A quadratic path at factor 8 reads about 8.
     */
    public const LIMIT = 3.0;

    /**
     * @param \Closure(): mixed $small
     * @param \Closure(): mixed $large Work on an input `$factor` times the size of `$small`'s.
     * @param int $factor
     * @param int $rounds Samples per attempt; the fastest of each side counts.
     * @param int $attempts Fresh measurements before giving up: noise passes on a retry, a quadratic path never does.
     * @param float $limit The limit the caller asserts: a reading above it is measured again.
     * @param (\Closure(): int)|null $clock Microseconds spent so far; process CPU time when null.
     *
     * @return float The lowest excess growth seen.
     */
    public static function excess(
        Closure $small,
        Closure $large,
        int $factor,
        int $rounds = 3,
        int $attempts = 3,
        float $limit = self::LIMIT,
        ?Closure $clock = null,
    ): float {
        $clock ??= self::cpuMicros(...);
        $small();
        $large();
        $best = INF;
        for ($attempt = 0; $attempt < $attempts; $attempt++) {
            $batch = INF;
            $single = INF;
            for ($round = 0; $round < $rounds; $round++) {
                gc_collect_cycles();
                $start = $clock();
                for ($i = 0; $i < $factor; $i++) {
                    $small();
                }
                $batch = min($batch, $clock() - $start);
                gc_collect_cycles();
                $start = $clock();
                $large();
                $single = min($single, $clock() - $start);
            }
            $best = min($best, $single / max(1, $batch));
            if ($best <= $limit) {
                break;
            }
        }

        return $best;
    }

    /**
     * The control of a linearity test: the excess of the same work made quadratic on purpose, by running it again on
     * every half step up to the full size. It shows that the measurement tells quadratic work from linear work on this
     * input, not that a regression with a small quadratic term reaches the limit. Linear work reads about 5.7 here at
     * factor 8 and 11 at factor 16.
     *
     * @param \Closure(int): mixed $work Work on an input of the given size.
     * @param int $size Size of the small input.
     * @param int $factor
     */
    public static function quadraticExcess(Closure $work, int $size, int $factor = 8): float
    {
        $rerun = static function (int $steps) use ($work, $size): void {
            for ($step = 1; $step <= $steps; $step++) {
                $work(intdiv($size * $step, 2));
            }
        };

        return self::excess(static fn () => $rerun(2), static fn () => $rerun(2 * $factor), $factor, 2, 1);
    }

    private static function cpuMicros(): int
    {
        $usage = getrusage();
        if ($usage === false) {
            return intdiv(hrtime(true), 1000);
        }

        return ($usage['ru_utime.tv_sec'] + $usage['ru_stime.tv_sec']) * 1000000
            + $usage['ru_utime.tv_usec'] + $usage['ru_stime.tv_usec'];
    }
}
