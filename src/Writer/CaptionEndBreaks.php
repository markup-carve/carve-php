<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use Generator;
use MarkupCarve\Carve\Ast\BlockNode;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Caption;
use MarkupCarve\Carve\Ast\Node\DefinitionDescription;
use MarkupCarve\Carve\Ast\Node\DefinitionTerm;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Node\Line;
use MarkupCarve\Carve\Ast\Node\ListItem;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Ruby;
use MarkupCarve\Carve\Ast\Node\SmallCaps;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\Text;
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
        $blocks = iterator_to_array($this->blocks($caption, $path));
        // A text of line feeds writes nothing behind other content. Alone, it is the content that the caption loses.
        [$last, $end] = $this->contentEnd($blocks, self::BLANKS . "\n") ?? $this->contentEnd($blocks, self::BLANKS) ?? ['', 0];
        $isBehind = false;
        foreach ($blocks as $at => $block) {
            $content = $this->read->childList($block);
            $below = $at . '/children/';
            $start = match (true) {
                $at === $last => min($end, $this->lastBreaks($content, $below, $known)),
                $isBehind => 0,
                // In a block that holds this one, the last break alone can be the lost one.
                strrpos($at, '/children/') !== strlen($path) => count($content),
                default => $this->lastBreaks($content, $below, $known),
            };
            $isBehind = $isBehind || $at === $last;
            foreach (array_slice($content, $start, null, true) as $index => $node) {
                if ($node instanceof SoftBreak && !isset($known[$below . $index])) {
                    $entries[] = (new LossEntry())->node($node, $below . $index);
                }
            }
        }

        return $entries;
    }

    /**
     * The blocks below `$parent`, by path, with those in a block that holds only blocks, items or lines in its place. A block with
     * a caption stays whole, since its caption is written behind its content.
     *
     * @return \Generator<string, \MarkupCarve\Carve\Ast\Node>
     */
    private function blocks(Node $parent, string $path): Generator
    {
        foreach ($this->read->childList($parent) as $at => $block) {
            $first = $this->read->childList($block)[0] ?? null;
            if ($first !== null && $this->isPart($first) && $this->read->node($block, 'caption') === null) {
                yield from $this->blocks($block, $path . '/children/' . $at);
            } else {
                yield $path . '/children/' . $at => $block;
            }
        }
    }

    private function isPart(Node $node): bool
    {
        return $node instanceof BlockNode || $node instanceof ListItem || $node instanceof Line || $node instanceof DefinitionTerm
            || $node instanceof DefinitionDescription;
    }

    /**
     * @param array<string, \MarkupCarve\Carve\Ast\Node> $blocks By path.
     * @param string $blanks The characters of a text that writes nothing.
     *
     * @return array{string, int}|null The path of the last block that writes something, and the number of its nodes up to the
     *   last one that does. Of a block that is no heading, line, term or plain paragraph, all nodes count. Null where no block writes
     *   anything.
     */
    private function contentEnd(array $blocks, string $blanks): ?array
    {
        foreach (array_reverse($blocks) as $path => $block) {
            $nodes = $this->read->childList($block);
            $end = count($nodes);
            $isText = $block instanceof Heading || $block instanceof Line || $block instanceof DefinitionTerm;
            if (!$isText && (!$block instanceof Paragraph || $block->caption !== null)) {
                return [$path, $end];
            }
            while ($end > 0 && $this->isBlank($nodes[$end - 1], $blanks)) {
                $end--;
            }
            if ($end > 0) {
                return [$path, $end];
            }
        }

        return null;
    }

    private function isBlank(Node $node, string $blanks): bool
    {
        return match (true) {
            $node instanceof SoftBreak => true,
            $node instanceof Ruby => $node->pairs === [],
            $node instanceof Text => trim($node->value, $blanks) === '',
            $node instanceof SmallCaps => $this->areBlank($node, $blanks),
            default => $this->read->holdNothing([$node]) || $this->read->writesNothing($node),
        };
    }

    private function areBlank(SmallCaps $node, string $blanks): bool
    {
        foreach ($this->read->childList($node) as $child) {
            if (!$this->isBlank($child, $blanks)) {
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
