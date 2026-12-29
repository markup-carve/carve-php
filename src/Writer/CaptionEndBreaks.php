<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Caption;
use MarkupCarve\Carve\Ast\Node\Delete;
use MarkupCarve\Carve\Ast\Node\Emphasis;
use MarkupCarve\Carve\Ast\Node\Highlight;
use MarkupCarve\Carve\Ast\Node\Insert;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Ruby;
use MarkupCarve\Carve\Ast\Node\SmallCaps;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\Strike;
use MarkupCarve\Carve\Ast\Node\Strong;
use MarkupCarve\Carve\Ast\Node\Subscript;
use MarkupCarve\Carve\Ast\Node\Superscript;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\Node\Underline;
use MarkupCarve\Carve\Diagnostics\Diagnostic;

/**
 * C2-W-117: no line of the source holds a soft break behind the last content of a caption, so each one there is lost. At the end
 * of another block in the caption, a break can be the line end in front of the next block. There each of them is lost where
 * the last one is.
 *
 * @internal
 */
final readonly class CaptionEndBreaks
{
    /**
     * @var string
     */
    private const BLANKS = " \t";

    /**
     * @var array<class-string, true> The nodes that write nothing where they are lost without content. Another lost node, such
     *   as a link, can be written as text.
     */
    private const MARKS = [
        Delete::class => true,
        Emphasis::class => true,
        Highlight::class => true,
        Insert::class => true,
        SmallCaps::class => true,
        Strike::class => true,
        Strong::class => true,
        Subscript::class => true,
        Superscript::class => true,
        Underline::class => true,
    ];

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
        $blocks = $this->read->childList($caption);
        // A text of line feeds writes nothing behind other content. Alone, it is the content that the caption loses.
        [$last, $end] = $this->contentEnd($blocks, $path, $known, self::BLANKS . "\n")
            ?? $this->contentEnd($blocks, $path, $known, self::BLANKS) ?? [count($blocks), 0];
        foreach ($blocks as $at => $block) {
            $content = $this->read->childList($block);
            $below = $path . '/children/' . $at . '/children/';
            $start = match (true) {
                $at === $last => min($end, $this->lastBreaks($content, $below, $known)),
                $at > $last && !isset($known[$path . '/children/' . $at]) => 0,
                default => $this->lastBreaks($content, $below, $known),
            };
            foreach (array_slice($content, $start, null, true) as $index => $node) {
                if ($node instanceof SoftBreak && !isset($known[$below . $index])) {
                    $entries[] = (new LossEntry())->node($node, $below . $index);
                }
            }
        }

        return $entries;
    }

    /**
     * @param array<\MarkupCarve\Carve\Ast\Node> $blocks
     * @param string $path The path of the caption.
     * @param array<string, true> $known The reported paths.
     * @param string $blanks The characters of a text that writes nothing.
     *
     * @return array{int, int}|null The last block that writes something, and the number of its nodes up to the last one that
     *   does. Of a block that is no plain paragraph, all nodes count. Null where no block writes anything.
     */
    private function contentEnd(array $blocks, string $path, array $known, string $blanks): ?array
    {
        for ($at = count($blocks) - 1; $at >= 0; $at--) {
            $nodes = $this->read->childList($blocks[$at]);
            $end = count($nodes);
            if (!$blocks[$at] instanceof Paragraph || $blocks[$at]->caption !== null) {
                return [$at, $end];
            }
            $below = $path . '/children/' . $at . '/children/';
            while ($end > 0 && $this->isBlank($nodes[$end - 1], isset($known[$below . ($end - 1)]), $blanks)) {
                $end--;
            }
            if ($end > 0) {
                return [$at, $end];
            }
        }

        return null;
    }

    private function isBlank(Node $node, bool $isLost, string $blanks): bool
    {
        return match (true) {
            $node instanceof SoftBreak => true,
            $node instanceof Ruby => $node->pairs === [],
            $node instanceof Text => trim($node->value, $blanks) === '',
            default => $isLost && isset(self::MARKS[$node::class]) && $this->isEmpty($node),
        };
    }

    private function isEmpty(Node $mark): bool
    {
        foreach ($this->read->childList($mark) as $child) {
            if (!$child instanceof Text || $child->value !== '') {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<\MarkupCarve\Carve\Ast\Node> $nodes
     * @param string $below
     * @param array<string, true> $known The reported paths.
     *
     * @return int The index of the first of the breaks at the end of `$nodes`, or their number where the last one has no report.
     */
    private function lastBreaks(array $nodes, string $below, array $known): int
    {
        $start = count($nodes);
        if (isset($known[$below . ($start - 1)])) {
            while ($start > 0 && $nodes[$start - 1] instanceof SoftBreak) {
                $start--;
            }
        }

        return $start;
    }
}
