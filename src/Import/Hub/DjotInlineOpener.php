<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

/**
 * An open delimiter or bracket of djot.js.
 *
 * @internal
 */
final class DjotInlineOpener
{
    /**
     * @var \MarkupCarve\Carve\Import\Hub\DjotInlineEvent|null What follows the bracket's `]`: a destination or a reference label.
     */
    public ?DjotInlineEvent $target = null;

    /**
     * @var int The match of the `]` that ends the label.
     */
    public int $labelMatch = 0;

    public int $labelEnd = -1;

    public function __construct(public readonly int $match, public readonly int $start, public readonly int $end)
    {
    }

    public function expect(DjotInlineEvent $target, int $labelMatch, int $labelEnd): void
    {
        $this->target = $target;
        $this->labelMatch = $labelMatch;
        $this->labelEnd = $labelEnd;
    }

    public function forget(): void
    {
        $this->target = null;
        $this->labelEnd = -1;
    }
}
