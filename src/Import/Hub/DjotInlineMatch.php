<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

/**
 * One inline event over the bytes `$start` to `$end`, both included. A later closer changes the event of its opener.
 *
 * @internal
 */
final class DjotInlineMatch
{
    /**
     * @param \MarkupCarve\Carve\Import\Hub\DjotInlineEvent $event
     * @param int $start
     * @param int $end
     * @param string $value The content of a verbatim span, or the address of an autolink.
     * @param string $format The format of a raw span.
     * @param bool $escaped Whether a backslash escapes the character.
     * @param \MarkupCarve\Carve\Import\Hub\DjotDelimiter|null $delimiter The delimiter of a pair.
     * @param \MarkupCarve\Carve\Import\Hub\DjotAttributeGroup|null $group
     * @param int $close The index of the match that closes a destination or reference label, whose content is source text.
     */
    public function __construct(
        public DjotInlineEvent $event,
        public int $start,
        public int $end,
        public readonly string $value = '',
        public readonly string $format = '',
        public readonly bool $escaped = false,
        public ?DjotDelimiter $delimiter = null,
        public readonly ?DjotAttributeGroup $group = null,
        public int $close = 0,
    ) {
    }
}
