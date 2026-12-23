<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Lint;

use MarkupCarve\Carve\Inline\Content;
use MarkupCarve\Carve\Inline\InlineContext;
use MarkupCarve\Carve\Inline\Scanner;

/**
 * C2-I-118: which `]` of a content close a pair when the content reaches the depth cap.
 *
 * @internal
 */
final readonly class CappedPairs
{
    /**
     * Null where no opener is refused.
     *
     * @var array<int, true>|null
     */
    private ?array $ends;

    /**
     * @param string $document
     * @param array<int> $lines The start and the end of each line of the content.
     */
    public function __construct(string $document, array $lines)
    {
        $content = new Content($document, $lines);
        $scanner = new Scanner($content, new InlineContext(), 0);
        if ($scanner->capTracking) {
            $scanner->scan();
        }
        $this->ends = $scanner->capHit ? array_fill_keys(array_map($content->src(...), $scanner->pairCloses), true) : null;
    }

    /**
     * Whether the `]` at an offset of the document may close a pair.
     */
    public function mayEndAt(int $at): bool
    {
        return $this->ends === null || isset($this->ends[$at]);
    }
}
