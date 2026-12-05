<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

/**
 * Internal engine type.
 *
 * @internal
 */
final class ChainStep
{
    public ?Escape $escape = null;

    public int $source = 0;

    public int $written = 0;

    public function __construct(
        public readonly int $chars,
        public readonly int $parses,
        public readonly int $logged,
        public readonly int $checks,
        public readonly int $charges,
    ) {
    }

    public static function start(WriterState $w): self
    {
        $pass = $w->pass;

        return new self(
            $w->shared->chars,
            $w->shared->parses,
            $pass === null ? 0 : count($pass->logged),
            $pass === null ? 0 : count($pass->checks),
            $pass === null ? 0 : count($pass->charges),
        );
    }
}
