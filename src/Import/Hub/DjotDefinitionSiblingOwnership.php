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
        $firstMarker = $this->lists->parseListItemMarker(ltrim($this->sourceLines[$firstAt] ?? '', " \t"));
        if ($firstMarker === null) {
            return false;
        }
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
            if ($indent > $column) {
                if ($blank && $this->lists->parseListItemMarker(ltrim($source, " \t")) === null) {
                    return true;
                }
                // A blank within a nested item does not space this list's sibling items.
                $blank = false;

                continue;
            }
            if ($indent === $column) {
                $marker = $this->lists->parseListItemMarker(ltrim($source, " \t"));
                if ($marker === null || !$this->lists->itemMatchesList($firstMarker, $marker)) {
                    break;
                }
                if ($blank) {
                    return true;
                }
            }
        }

        return false;
    }

    public function move(ListItem $parent, DefinitionList $definitions, int $sourceStart, int $siblingAt): ?ListBlock
    {
        $splitAt = $this->splitAt($sourceStart, $siblingAt);
        $children = $definitions->getChildren();
        foreach ($children as $index => $description) {
            if (!$description instanceof DefinitionDescription) {
                continue;
            }
            $sibling = $this->moveDescriptionSiblings($parent, $description, $splitAt, $siblingAt);
            if ($sibling === null) {
                continue;
            }
            $later = new DefinitionList();
            foreach (array_slice($children, $index + 1) as $node) {
                $definitions->removeChild($node);
                $later->appendChild($node);
            }
            if ($later->getChildren() !== []) {
                $parent->appendChild($later);
            }

            return $sibling;
        }

        return null;
    }

    private function moveDescriptionSiblings(ListItem $parent, DefinitionDescription $description, int $splitAt, int $siblingAt): ?ListBlock
    {
        $parts = $description->getChildren();
        foreach ($parts as $index => $part) {
            if (!$part instanceof ListBlock) {
                continue;
            }
            $count = count($part->getChildren());
            if ($splitAt >= $count) {
                $splitAt -= $count;

                continue;
            }
            if ($this->hasEarlierDefinitions($parts, $index)) {
                return null;
            }
            $sibling = $this->splitList($part, $splitAt, $siblingAt);
            if ($sibling === null) {
                return null;
            }
            if ($sibling === $part) {
                $description->removeChild($part);
            }
            $parent->appendChild($sibling);
            foreach (array_slice($parts, $index + 1) as $following) {
                $description->removeChild($following);
                $parent->appendChild($following);
            }

            return $sibling;
        }

        return null;
    }

    private function splitAt(int $sourceStart, int $siblingAt): int
    {
        $indents = [];
        $codeWidth = 0;
        $fence = '';
        $divFence = 0;
        for ($at = $sourceStart + 1; $at < $siblingAt; $at++) {
            $source = $this->sourceLines[$at] ?? '';
            if ($this->fenceLine($source, $fence)) {
                continue;
            }
            if ($fence !== '') {
                continue;
            }
            if ($divFence > 0) {
                if (preg_match('/^\s*:{' . $divFence . ',}\s*$/', $source) === 1) {
                    $divFence = 0;
                }

                continue;
            }
            if (preg_match('/^\s*(:{3,})(?:\s|$)/', $source, $divMatch) === 1) {
                $divFence = strlen($divMatch[1]);

                continue;
            }
            if (trim($source) === '') {
                $codeWidth = 0;

                continue;
            }
            if ($codeWidth === 0) {
                $marker = $this->lists->parseListItemMarker(ltrim($source, " \t"));
                if ($marker !== null && $marker['type'] === ListBlock::TYPE_DEFINITION) {
                    $marker = $this->lists->parseListItemMarker($marker['content']);
                }
                if ($marker !== null && $marker['type'] !== ListBlock::TYPE_DEFINITION) {
                    $indents[] = strspn($source, " \t");
                }
            }
            $codeWidth = $this->codeWidthAfter($source, $codeWidth);
        }

        if ($indents === []) {
            return 0;
        }
        $ownerIndent = min($indents);
        $count = 0;
        foreach ($indents as $indent) {
            if ($indent === $ownerIndent) {
                $count++;
            }
        }

        return $count;
    }

    private function fenceLine(string $source, string &$fence): bool
    {
        if (preg_match('/^\s*(`{3,}|~{3,})(.*)$/', $source, $matches) !== 1) {
            return false;
        }
        $run = $matches[1];
        if ($fence === '') {
            $fence = $run;
        } elseif ($run[0] === $fence[0] && strlen($run) >= strlen($fence) && trim($matches[2]) === '') {
            $fence = '';
        }

        return true;
    }

    private function codeWidthAfter(string $source, int $open): int
    {
        $at = 0;
        while (($tick = strpos($source, '`', $at)) !== false) {
            $width = strspn($source, '`', $tick);
            if ($open !== 0 && $width === $open) {
                $open = 0;
            } elseif ($open === 0 && !$this->escapedTick($source, $tick)) {
                $open = $width;
            }
            $at = $tick + $width;
        }

        return $open;
    }

    private function escapedTick(string $source, int $tick): bool
    {
        $slashes = 0;
        for ($at = $tick - 1; $at >= 0 && $source[$at] === '\\'; $at--) {
            $slashes++;
        }

        return $slashes % 2 === 1;
    }

    private function splitList(ListBlock $list, int $at, int $siblingAt): ?ListBlock
    {
        if ($at === 0) {
            return $list;
        }
        $items = $list->getChildren();
        if ($at >= count($items)) {
            return null;
        }
        $source = ltrim($this->sourceLines[$siblingAt] ?? '', " \t");
        $marker = $this->lists->parseListItemMarker($source);
        $start = $marker['start'] ?? ($list->getStart() + $at);
        $sibling = new ListBlock($list->getListType(), $start, $list->isTight(), $list->getMarker(), $list->getStyle());
        foreach (array_slice($items, $at) as $item) {
            $list->removeChild($item);
            $sibling->appendChild($item);
        }

        return $sibling;
    }

    /**
     * Whether an earlier nested definition keeps the list inside the description.
     *
     * @param array<\Djot\Node\Node> $parts
     * @param int $before
     */
    private function hasEarlierDefinitions(array $parts, int $before): bool
    {
        foreach (array_slice($parts, 0, $before) as $part) {
            if ($part instanceof DefinitionList) {
                return true;
            }
        }

        return false;
    }
}
