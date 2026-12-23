<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Inline;

/**
 * What a scan knows of the images whose alt text keeps a `%%` as source (C2-I-024, C2-I-074), by the offset of their `!`.
 *
 * @internal
 */
final readonly class AltReading
{
    /**
     * @param array<int, true> $refused The openers that form no image.
     * @param array<int, true> $settled The images that keep one in a label while it is undecided which images form.
     * @param bool $undecided
     * @param array<int, true>|null $formed The images that formed in the scan before, once one ran.
     * @param array<int, true> $text The `%%`, or the labels that hold one, that are text with no image open too.
     */
    public function __construct(
        private array $refused = [],
        private array $settled = [],
        private bool $undecided = false,
        private ?array $formed = null,
        private array $text = [],
    ) {
    }

    /**
     * @param array<int, true> $formed
     */
    public function narrowed(array $formed): self
    {
        return new self($this->refused, $this->settled, true, $formed);
    }

    /**
     * @param array<int, true> $text
     */
    public function withText(array $text): self
    {
        return $text === [] ? $this : new self($this->refused, $this->settled, $this->undecided, $this->formed, $text);
    }

    /**
     * Whether the `%%` at an offset, or in the label that starts there, is text whatever image is open.
     */
    public function isText(int $at): bool
    {
        return isset($this->text[$at]);
    }

    public function narrowsImages(): bool
    {
        return $this->undecided && $this->formed === null;
    }

    /**
     * Whether an open image keeps a `%%`.
     *
     * @param int $image
     * @param bool $inLabel Whether the `%%` stands in a label of the alt text.
     */
    public function keeps(int $image, bool $inLabel): bool
    {
        if (!$this->undecided) {
            return !isset($this->refused[$image]);
        }

        return ($this->formed === null || isset($this->formed[$image])) && (!$inLabel || isset($this->settled[$image]));
    }
}
