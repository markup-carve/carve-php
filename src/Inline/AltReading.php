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
     * @param array<int, true> $settled The images that form, whatever the scan reads behind them.
     * @param bool $undecided Whether it is open which of the others form; then a label keeps none in them.
     * @param array<int, true>|null $formed Those of them that formed in the scan before.
     */
    public function __construct(
        private array $refused = [],
        private array $settled = [],
        private bool $undecided = false,
        private ?array $formed = null,
    ) {
    }

    /**
     * @param array<int, true> $formed
     */
    public function narrowed(array $formed): self
    {
        return new self($this->refused, $this->settled, true, $formed);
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
        if (isset($this->settled[$image]) || isset($this->refused[$image])) {
            return isset($this->settled[$image]);
        }

        return !$this->undecided || (!$inLabel && ($this->formed === null || isset($this->formed[$image])));
    }
}
