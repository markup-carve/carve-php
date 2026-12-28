<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Cli;

use MarkupCarve\Carve\Diagnostics\ByteRange;

/**
 * A reference that the fixes of a run broke or moved to another target.
 *
 * @internal
 */
final readonly class FixLostUse
{
    /**
     * @param string $group
     * @param int $at Its place in the fixed source, or in the source where the fixes replaced the text around it.
     * @param \MarkupCarve\Carve\Diagnostics\ByteRange|null $taker The label or heading of the source that has taken it over, or
     *   that makes a link of the text around it.
     * @param \MarkupCarve\Carve\Diagnostics\ByteRange|null $label Its label in the source, or all of one without a label.
     *   An edit beside it can end it, as in `HTML~~x~~`.
     * @param bool $inLink A link now stands around it.
     */
    public function __construct(
        public string $group,
        public int $at,
        public ?ByteRange $taker,
        public ?ByteRange $label,
        public bool $inLink = false,
    ) {
    }
}
