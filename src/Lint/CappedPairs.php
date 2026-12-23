<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Lint;

use MarkupCarve\Carve\Ast\Enum\RefForm;
use MarkupCarve\Carve\Ast\Node\Image;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Inline\Chars;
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
     * Whether a defined shortcut decides how many openers count.
     */
    public bool $countsShortcuts;

    /**
     * @param string $document
     * @param array<int> $lines The start and the end of each line of the content.
     * @param list<\MarkupCarve\Carve\Ast\Node> $nodes The nodes of the content; they tell which shortcuts are defined.
     */
    public function __construct(string $document, array $lines, array $nodes)
    {
        $content = new Content($document, $lines);
        $context = new InlineContext();
        $scanner = new Scanner($content, $context, 0);
        if ($scanner->capTracking) {
            foreach ($nodes as $node) {
                if (($node instanceof Link || $node instanceof Image) && $node->refForm === RefForm::Shortcut && $node->key !== null) {
                    $context->linkKeys[Chars::fold($node->key)] = true;
                }
            }
            $scanner->scan();
        }
        $this->countsShortcuts = $context->linkKeys !== [];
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
