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
     * `$joined` takes the place of `$before`, so it takes over its list: a copy per fragment would be quadratic.
     */
    public function join(Text $joined, Text $before, Text $after): void
    {
        $pieces = $this->pieces[$before] ?? new ArrayObject($this->placed($before));
        foreach ($this->placed($after) as $piece) {
            $pieces->append($piece);
        }
        $this->pieces[$joined] = $pieces;
    }

    /**
     * @return array<int, array{int, int}> The start and end byte of each piece.
     */
    public function of(Text $text): array
    {
        return ($this->pieces[$text] ?? null)?->getArrayCopy() ?? [];
    }

    /**
     * @return array<int, array{int, int}>
     */
    private function placed(Text $text): array
    {
        return $text->pos === null ? [] : [[$text->pos->startOffset, $text->pos->endOffset]];
    }
}
