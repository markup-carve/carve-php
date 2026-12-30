<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Lint;

/**
 * A bare colon run outside verbatim text, with the colon containers open at it.
 *
 * @internal
 */
final class ColonRun
{
    /**
     * @var array<\MarkupCarve\Carve\Lint\ColonContainer> Innermost first.
     */
    public array $open = [];

    public bool $closesContainer = false;

    public bool $ownCloser = false;

    public function __construct(
        public readonly int $line,
        public readonly int $lineStart,
        public readonly int $start,
        public readonly int $width,
    ) {
    }
}
