<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Inline;

/**
 * The `%%` one scan met behind an open image, and how it read them (C2-I-074).
 *
 * @internal
 */
final class AltPercents
{
    /**
     * Whether a `%%` was kept as alt source before it was known which images form.
     */
    public bool $undecided = false;

    /**
     * Where a `%%` was kept as alt source, or where the label that holds it starts.
     *
     * @var array<int>
     */
    private array $kept = [];

    public function __construct(private readonly AltReading $reading)
    {
    }

    /**
     * Whether an image keeps the `%%` at an offset, or the one in the label that starts there.
     *
     * @param array<int> $images The open images.
     * @param int $at
     * @param bool $inLabel
     */
    public function keep(array $images, int $at, bool $inLabel): bool
    {
        if ($this->reading->isText($at)) {
            $this->kept[] = $at;

            return true;
        }
        foreach ($images as $image) {
            if ($this->reading->keeps($image, $inLabel)) {
                $this->kept[] = $at;
                $this->undecided = $this->undecided || $this->reading->narrowsImages();

                return true;
            }
        }

        return false;
    }

    /**
     * The first `%%` kept as alt source that stands in no image which formed.
     *
     * @param array<int, int> $formed The closing bracket of each image that formed, by its `!`.
     */
    public function firstMisread(array $formed): ?int
    {
        return $this->misread($formed)[0] ?? null;
    }

    /**
     * The `%%` kept as alt source inside the images which formed.
     *
     * @param array<int, int> $formed
     *
     * @return array<int, true>
     */
    public function inFormed(array $formed): array
    {
        return array_fill_keys(array_diff($this->kept, $this->misread($formed)), true);
    }

    /**
     * Each `%%` kept as alt source that stands in no image which formed, in source order.
     *
     * @param array<int, int> $formed
     *
     * @return list<int>
     */
    private function misread(array $formed): array
    {
        $misread = [];
        ksort($formed);
        sort($this->kept);
        $starts = array_keys($formed);
        $next = 0;
        $end = -1;
        foreach ($this->kept as $at) {
            while (isset($starts[$next]) && $starts[$next] < $at) {
                $end = max($end, $formed[$starts[$next]]);
                $next++;
            }
            if ($at >= $end) {
                $misread[] = $at;
            }
        }

        return $misread;
    }
}
