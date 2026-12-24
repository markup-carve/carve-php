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

    /**
     * The start of the outermost image that kept each of them, by offset.
     *
     * @var array<int, int>
     */
    public array $keepers = [];

    /**
     * The offset of each `%%` behind an open image that was no alt source, by its place.
     *
     * @var array<int, int>
     */
    private array $cuts = [];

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
        if ($this->isKept($images, $at, $label)) {
            $this->kept[$place] = $at;

            return true;
        }
        $this->cuts[$place] = $at;

        return false;
    }

    /**
     * @param array<int> $images
     * @param int $at
     * @param int|null $label
     */
    private function isKept(array $images, int $at, ?int $label): bool
    {
        if ($this->reading->isComment($label ?? $at)) {
            return false;
        }
        foreach ($images as $image) {
            if ($this->reading->keeps($image, $label !== null)) {
                $this->undecided = $this->undecided || $this->reading->narrowsImages();
                $this->keepers[$at] = min($image, $this->reading->keeper($at), $this->keepers[$at] ?? PHP_INT_MAX);

                return true;
            }
        }

        if ($this->reading->isText($at, $label)) {
            $this->keepers[$at] = $this->reading->keeper($at);

            return true;
        }

        return false;
    }

    /**
     * The images of a scan, but none at a refused opener that closed only because a `%%` in it was read as a comment.
     *
     * @param array<int, int> $formed The closing bracket of each image that formed, by its `!`.
     *
     * @return array<int, int>
     */
    public function images(array $formed): array
    {
        if ($this->cuts === []) {
            return $formed;
        }
        $cuts = array_keys($this->cuts);
        sort($cuts);
        ksort($formed);
        $next = 0;
        foreach ($formed as $start => $close) {
            while (isset($cuts[$next]) && $cuts[$next] < $start) {
                $next++;
            }
            if (($cuts[$next] ?? $close) < $close && $this->reading->isRefused($start)) {
                unset($formed[$start]);
            }
        }

        return $formed;
    }

    /**
     * The `%%` that were kept, by their places, up to the last one in an image that formed.
     *
     * @param array<int, int> $formed The closing bracket of each image, by its `!`.
     *
     * @return array<int, int>
     */
    public function inImages(array $formed): array
    {
        $images = new TextNoteSpans($this->images($formed));
        $places = array_filter(array_keys($this->kept), $images->covers(...));
        $last = $places === [] ? -1 : max($places);

        return array_filter($this->kept, static fn (int $place): bool => $place <= $last, ARRAY_FILTER_USE_KEY);
    }
}
