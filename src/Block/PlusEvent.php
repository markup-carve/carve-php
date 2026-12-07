<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Block;

use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Node;
use WeakMap;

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
     * The plus forms of each readonly document a typed parse made.
     *
     * @var \WeakMap<\MarkupCarve\Carve\Ast\Generated\Document, array<int, self>>|null
     */
    private static ?WeakMap $typed = null;

    /**
     * @param \MarkupCarve\Carve\Ast\Generated\Document $doc
     * @param array<int, self> $events
     */
    public static function remember(Document $doc, array $events): void
    {
        if ($events === [] && self::$typed === null) {
            return;
        }
        self::$typed ??= new WeakMap();
        if ($events === []) {
            unset(self::$typed[$doc]);

            return;
        }
        self::$typed[$doc] = $events;
    }

    /**
     * The plus forms the parse recorded on a document.
     *
     * @param \MarkupCarve\Carve\Node|\MarkupCarve\Carve\Ast\Generated\Document $doc
     *
     * @return array<\MarkupCarve\Carve\Block\PlusEvent>
     */
    public static function of(Node|Document $doc): array
    {
        if ($doc instanceof Document) {
            return self::$typed !== null && isset(self::$typed[$doc]) ? array_values(self::$typed[$doc]) : [];
        }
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
