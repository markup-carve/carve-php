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
     * The offset of each `%%` kept as alt source, by its place: that offset, or the one of the label it would cut.
     *
     * @var array<int, int>
     */
    public array $kept = [];

    public function __construct(private readonly AltReading $reading)
    {
    }

    /**
     * Whether an image keeps the `%%` at an offset.
     *
     * A `%%` that is text cuts no label, but one that cuts a label may still be text behind the bracket of that label.
     *
     * @param array<int> $images The open images.
     * @param int $at
     * @param int|null $label The place of the label it would cut.
     */
    public function keep(array $images, int $at, ?int $label): bool
    {
        $place = $label ?? $at;
        if ($this->reading->isComment($place)) {
            return false;
        }
        if ($this->reading->isText($at)) {
            $this->kept[$place] = $at;

            return true;
        }
        foreach ($images as $image) {
            if ($this->reading->keeps($image, $label !== null)) {
                $this->kept[$place] = $at;
                $this->undecided = $this->undecided || $this->reading->narrowsImages();

                return true;
            }
        }

        return false;
    }

    /**
     * The `%%` kept up to the last one that stands in an image which formed.
     *
     * @param array<int, int> $formed The closing bracket of each image that formed, by its `!`.
     *
     * @return array<int, true>
     */
    public function restedOn(array $formed): array
    {
        $images = new TextNoteSpans($formed);
        krsort($this->kept);
        $index = 0;
        foreach (array_keys($this->kept) as $place) {
            if ($images->covers($place)) {
                return array_fill_keys(array_slice($this->kept, $index), true);
            }
            $index++;
        }

        return [];
    }

    /**
     * The first place of a kept `%%` that stands in no image which formed.
     *
     * @param array<int, int> $formed The closing bracket of each image that formed, by its `!`.
     * @param array<int, int> $kept The kept `%%` by their places.
     */
    public static function firstOutside(array $formed, array $kept): ?int
    {
        ksort($formed);
        ksort($kept);
        $starts = array_keys($formed);
        $next = 0;
        $end = -1;
        foreach (array_keys($kept) as $at) {
            while (isset($starts[$next]) && $starts[$next] < $at) {
                $end = max($end, $formed[$starts[$next]]);
                $next++;
            }
            if ($at >= $end) {
                return $at;
            }
        }

        return null;
    }
}
