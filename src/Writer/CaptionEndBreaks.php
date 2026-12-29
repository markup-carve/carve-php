<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node\Caption;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Diagnostics\Diagnostic;

/**
 * C2-W-117: no soft break at the end of a block in a caption is written, so each of them is lost where the last one is.
 *
 * @internal
 */
final readonly class CaptionEndBreaks
{
    public function __construct(private NodeRead $read)
    {
    }

    /**
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $entries The reports in the caption.
     * @param \MarkupCarve\Carve\Ast\Node\Caption $caption
     * @param string $path
     *
     * @return array<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    public function with(array $entries, Caption $caption, string $path): array
    {
        $known = array_fill_keys(array_map(static fn (Diagnostic $entry): string => (string)$entry->path, $entries), true);
        foreach ($this->read->childList($caption) as $at => $block) {
            $content = $this->read->childList($block);
            $below = $path . '/children/' . $at . '/children/';
            $last = count($content) - 1;
            if (!isset($known[$below . $last])) {
                continue;
            }
            for ($end = $last; $end >= 0 && $content[$end] instanceof SoftBreak; $end--) {
                if (!isset($known[$below . $end])) {
                    $entries[] = (new LossEntry())->node($content[$end], $below . $end);
                }
            }
        }

        return $entries;
    }
}
