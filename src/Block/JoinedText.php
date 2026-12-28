<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Block;

use ArrayObject;
use MarkupCarve\Carve\Ast\Node\Text;
use WeakMap;

/**
 * The source pieces of each text a continuation row joined (C2-B-184). Such a text has no position (C2-A-158), but lint
 * reads each piece as a text run of its own (C2-W-140).
 *
 * @internal
 */
final class JoinedText
{
    /**
     * @var \WeakMap<\MarkupCarve\Carve\Ast\Node\Text, \ArrayObject<int, array{int, int}>>
     */
    private WeakMap $pieces;

    public function __construct()
    {
        $this->pieces = new WeakMap();
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node\Text $text
     * @param \ArrayObject<int, array{int, int}> $pieces The start and end byte of each piece.
     */
    public function keep(Text $text, ArrayObject $pieces): void
    {
        $this->pieces[$text] = $pieces;
    }

    /**
     * @return array<int, array{int, int}> The start and end byte of each piece.
     */
    public function of(Text $text): array
    {
        return ($this->pieces[$text] ?? null)?->getArrayCopy() ?? [];
    }
}
