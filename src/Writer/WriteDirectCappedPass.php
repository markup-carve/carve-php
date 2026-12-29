<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Generated\WriterInline as Atom;
use MarkupCarve\Carve\Layout\Layout;

/**
 * A parsed capped paragraph takes the ordered Stage B pass directly. The pass already writes and verifies the group,
 * so a local candidate before it repeats the full paragraph work.
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 * @internal
 */
trait WriteDirectCappedPass
{
    /**
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, DecodedValue> $options
     * @param string|null $parsed
     */
    private function directCappedPass(Node $tree, ?Layout $layout, array $options, ?string $parsed): ?WriteResult
    {
        if ($parsed === null || isset($options['extensions']) || substr_count($parsed, Atom::OPEN) < Tables::INLINE_DEPTH) {
            return null;
        }
        $children = $this->nodeRead->children($tree);
        if (!is_array($children) || count($children) !== 1 || !$this->nodeRead->is($children[0], NodeType::Paragraph)) {
            return null;
        }
        // A terminal paired construct may take its canonical braced form from the local writer even when the Stage B
        // source reads back. Keep that local choice; a trailing text node leaves no pair form to choose at the edge.
        $inlines = $this->nodeRead->children($children[0]);
        if (!is_array($inlines) || $inlines === [] || !$this->nodeRead->is($inlines[array_key_last($inlines)], NodeType::Text)) {
            return null;
        }
        $depth = 0;
        if (!$this->reachesBracketCap($inlines, $depth)) {
            return null;
        }
        $verified = false;
        $candidate = $this->passesResult($tree, $layout, $options, $parsed, verified: $verified);
        if (
            !is_string($candidate)
            || (!$verified && !$this->readsBack($candidate, $this->trimmedPrint($tree, $layout, $options), $options))
            || $this->losesCarriageReturn($tree, $candidate, $options)
        ) {
            return null;
        }

        return new WriteResult($candidate, []);
    }

    /**
     * C2-W-003, C2-I-118: counts the open brackets of the tree, not of the source, whose escapes, code runs and
     * attributes a format pass respells.
     *
     * @param array<\MarkupCarve\Carve\Ast\Node> $inlines
     * @param int $depth
     */
    private function reachesBracketCap(array $inlines, int &$depth): bool
    {
        foreach ($inlines as $inline) {
            if ($this->nodeRead->is($inline, NodeType::Text)) {
                if ($this->textReachesCap($this->nodeRead->str($inline, 'value'), $depth)) {
                    return true;
                }

                continue;
            }
            $before = $depth;
            $bracketed = $this->nodeRead->isAny(
                $inline,
                [NodeType::Link, NodeType::Image, NodeType::Span, NodeType::InlineFootnote, NodeType::FootnoteRef],
            );
            if ($bracketed && ++$depth >= Tables::INLINE_DEPTH) {
                return true;
            }
            if (
                $this->textReachesCap($this->nodeRead->str($inline, 'alt'), $depth)
                || $this->reachesBracketCap($this->nodeRead->childList($inline), $depth)
            ) {
                return true;
            }
            if ($bracketed) {
                $depth = $before;
            }
        }

        return false;
    }

    private function textReachesCap(string $text, int &$depth): bool
    {
        $brackets = Atom::OPEN . Atom::CLOSE;
        for ($at = strcspn($text, $brackets), $length = strlen($text); $at < $length; $at += strcspn($text, $brackets, $at)) {
            $depth = max(0, $depth + ($text[$at++] === Atom::OPEN ? 1 : -1));
            if ($depth >= Tables::INLINE_DEPTH) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param string $written
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, DecodedValue> $options
     */
    private function cappedReadsBack(Node $tree, string $written, ?Layout $layout, array $options): bool
    {
        return $this->readsBack($written, $this->trimmedPrint($tree, $layout, $options), $options)
            && !$this->losesCarriageReturn($tree, $written, $options);
    }

    /**
     * C2-W-117: the checks of a group pass over a lone CR that ends a line, whose loss a result without entries hides.
     *
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param string $written
     * @param array<string, DecodedValue> $options
     */
    private function losesCarriageReturn(Node $tree, string $written, array $options): bool
    {
        return str_contains($written, "\r") && !$this->readsBackAsTree($tree, $written, $options);
    }
}
