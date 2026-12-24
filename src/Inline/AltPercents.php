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
        if ($this->reading->isText($at)) {
            return true;
        }
        foreach ($images as $image) {
            if ($this->reading->keeps($image, $label !== null)) {
                $this->undecided = $this->undecided || $this->reading->narrowsImages();

                return true;
            }
        }

        return false;
    }

    /**
     * The offsets of the `%%` that were kept and cut no label, but for the labels known to be cut.
     *
     * @param array<int, int> $labelCuts The offset of each `%%` that cut a label, by the place of that label.
     *
     * @return array<int, true>
     */
    public function keptWhole(array $labelCuts): array
    {
        $cutting = array_filter($labelCuts, fn (int $place): bool => !$this->reading->isComment($place), ARRAY_FILTER_USE_KEY);

        return array_diff_key(array_fill_keys($this->kept, true), array_flip($cutting));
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
     * The `%%` that the images which formed rest on and the reading does not hold as text yet, by their places: each in
     * an image, and each kept before one of those.
     *
     * @param array<int, int> $formed The closing bracket of each image that formed, by its `!`.
     *
     * @return array<int, int>
     */
    public function newlyText(array $formed): array
    {
        $images = new TextNoteSpans($formed);
        $new = [];
        $last = -1;
        foreach ($this->kept + $this->cuts as $place => $at) {
            if (!$images->covers($place)) {
                continue;
            }
            $last = max($last, $place);
            if ($this->isNew($place, $at)) {
                $new[$place] = $at;
            }
        }
        foreach ($this->kept as $place => $at) {
            if ($place < $last && $this->isNew($place, $at)) {
                $new[$place] = $at;
            }
        }

        return $new;
    }

    private function isNew(int $place, int $at): bool
    {
        return !$this->reading->isComment($place) && !$this->reading->isText($at);
    }
}
