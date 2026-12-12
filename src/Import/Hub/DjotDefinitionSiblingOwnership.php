<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use Djot\Node\Block\DefinitionDescription;
use Djot\Node\Block\DefinitionList;
use Djot\Node\Block\ListBlock;
use Djot\Node\Block\ListItem;

/**
 * Source spacing of a list moved out of a definition description.
 *
 * @internal
 */
final class DjotDefinitionSiblingOwnership
{
    /**
     * @param array<string> $sourceLines
     * @param \MarkupCarve\Carve\Import\Hub\DjotListParser $lists
     */
    public function __construct(
        private readonly array $sourceLines,
        private readonly DjotListParser $lists,
    ) {
    }

    public function isLoose(int $firstAt): bool
    {
        $column = strspn($this->sourceLines[$firstAt] ?? '', " \t");
        $blank = false;
        for ($at = $firstAt + 1; isset($this->sourceLines[$at]); $at++) {
            $source = $this->sourceLines[$at];
            if (trim($source) === '') {
                $blank = true;

                continue;
            }
            $indent = strspn($source, " \t");
            if ($indent < $column) {
                break;
            }
            if ($indent === $column && $this->lists->parseListItemMarker(ltrim($source, " \t")) !== null && $blank) {
                return true;
            }
        }

        return false;
    }

    public function move(ListItem $parent, DefinitionList $definitions): ?ListBlock
    {
        $children = $definitions->getChildren();
        foreach ($children as $index => $description) {
            if (!$description instanceof DefinitionDescription) {
                continue;
            }
            $parts = $description->getChildren();
            if ($parts === []) {
                continue;
            }
            $inner = $parts[array_key_last($parts)] ?? null;
            if (!$inner instanceof ListBlock || $this->hasNestedDefinitions($parts)) {
                continue;
            }
            $description->removeChild($inner);
            $later = new DefinitionList();
            foreach (array_slice($children, $index + 1) as $node) {
                $definitions->removeChild($node);
                $later->appendChild($node);
            }
            $parent->appendChild($inner);
            if ($later->getChildren() !== []) {
                $parent->appendChild($later);
            }

            return $inner;
        }

        return null;
    }

    /**
     * @param array<\Djot\Node\Node> $parts
     */
    private function hasNestedDefinitions(array $parts): bool
    {
        foreach ($parts as $part) {
            if ($part instanceof DefinitionList) {
                return true;
            }
        }

        return false;
    }
}
