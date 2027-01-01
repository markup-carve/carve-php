<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Inline;

/**
 * A scan that came to its end, with its tokens and the notes that it read by, or null for one that opens every caret pair.
 *
 * @internal
 */
final readonly class NoteScan
{
    public function __construct(public Scanner $scanner, public TokenList $tokens, public ?NotePasses $notes)
    {
    }

    public function end(): int
    {
        return $this->scanner->end;
    }
}
