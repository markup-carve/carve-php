<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Cli;

/**
 * One replacement of a fix pass, in byte offsets of the source of that pass, with the finding it answers.
 *
 * @internal
 */
final readonly class FixEdit
{
    public function __construct(
        public int $start,
        public int $end,
        public string $text,
        public string $code,
        public FixSite $site,
        public ?FenceMove $fence = null,
    ) {
    }
}
