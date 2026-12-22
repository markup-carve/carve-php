<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Block;

/**
 * A plus form the block parser recognized, effective or refused, for `plus-attach` and `plus-refused`
 * (C2-W-162, C2-W-163) and the source layout (C2-L-025).
 *
 * @internal
 */
final class PlusEvent
{
    /**
     * @var string
     */
    public const BLANK_ABOVE = 'a blank line precedes the plus';

    /**
     * @var string
     */
    public const NEXT_BLANK = 'the next line is blank';

    /**
     * @var string
     */
    public const NEXT_INDENTED = 'the next line is indented';

    /**
     * @var string
     */
    public const COMMENT = 'a comment intervenes after a marker-line plus';

    /**
     * @var string
     */
    public const OTHER = 'another condition refuses the plus';

    /**
     * The refusal reason, a `when` of the `plus-refused` messages, or null for an effective plus.
     */
    public ?string $refused = null;

    public string $prefix = '';

    /**
     * The closer of the open body the plus ends (C2-B-256), or ''.
     */
    public string $closer = '';

    /**
     * Start and end offsets of the region lines that follow the plus line, the merged first line included.
     *
     * @var array<int, array{0: int, 1: int}>
     */
    public array $lines = [];

    /**
     * Start offsets of the region lines that continued the open leaf, whose text is therefore no marker.
     *
     * @var array<int, true>
     */
    public array $literal = [];

    public function __construct(
        public readonly bool $marker,
        public readonly int $ls,
        public readonly int $le,
        public readonly int $at,
    ) {
    }
}
