<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Block;

use MarkupCarve\Carve\Node;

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
     * Start and end offsets of the region lines that follow the plus line, the merged first line included.
     *
     * @var array<int, array{0: int, 1: int}>
     */
    public array $lines = [];

    /**
     * The plus forms the parse recorded on a document.
     *
     * @param \MarkupCarve\Carve\Node $doc
     *
     * @return array<\MarkupCarve\Carve\Block\PlusEvent>
     */
    public static function of(Node $doc): array
    {
        $events = $doc->layout['plus'] ?? null;
        if (!is_array($events)) {
            return [];
        }

        return array_values(array_filter($events, static fn (mixed $event): bool => $event instanceof self));
    }

    public function __construct(
        public readonly bool $marker,
        public readonly int $ls,
        public readonly int $le,
        public readonly int $at,
    ) {
    }
}
