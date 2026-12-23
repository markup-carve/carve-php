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
     * With neither set every open image keeps a `%%`, except in a label.
     *
     * @param array<int, true>|null $formed The images that formed in the scan before; only they keep one.
     * @param array<int, true>|null $refused The openers that form no image; every other one keeps one, in a label too.
     */
    public function __construct(private ?array $formed = null, private ?array $refused = null)
    {
    }

    public function isUndecided(): bool
    {
        return $this->formed === null && $this->refused === null;
    }

    /**
     * Whether an open image keeps a `%%`.
     *
     * @param int $image
     * @param bool $inLabel Whether the `%%` stands in a label of the alt text.
     */
    public function keeps(int $image, bool $inLabel): bool
    {
        if ($this->refused !== null) {
            return !isset($this->refused[$image]);
        }

        return !$inLabel && ($this->formed === null || isset($this->formed[$image]));
    }
}
