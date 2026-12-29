<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\NodeType;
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
     * C2-W-003: the source with its brackets bare, so that the backslashes of an earlier pass do not hide the cap.
     *
     * @var array<string, string>
     */
    private const BARE_BRACKETS = ['\\\\' => '', '\\[' => '[', '\\]' => ']'];

    /**
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, DecodedValue> $options
     * @param string|null $parsed
     */
    private function directCappedPass(Node $tree, ?Layout $layout, array $options, ?string $parsed): ?WriteResult
    {
        if ($parsed === null || isset($options['extensions']) || !$this->hasBracketCapRisk(strtr($parsed, self::BARE_BRACKETS))) {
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
