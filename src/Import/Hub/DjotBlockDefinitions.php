<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use Djot\Node\Block\DefinitionDescription;
use Djot\Node\Block\DefinitionList;
use Djot\Node\Block\DefinitionTerm;
use Djot\Node\Block\Footnote;
use Djot\Node\Block\ListBlock;
use Djot\Node\Block\ListItem;
use Djot\Node\Block\Paragraph;
use Djot\Node\Node;
use Djot\Parser\Utility\AttributeParser;
use Djot\Parser\Utility\IndentationHelper;
use Djot\Util\StringUtil;

/**
 * A cohesive part of the Djot block parser.
 *
 * @internal
 */
trait DjotBlockDefinitions
{
    /**
     * djot.js gives the attributes above a note to the note; the library keeps them for the next block.
     *
     * @param array<string> $lines
     * @param int $start
     * @param \Djot\Node\Node|null $parent
     * @param array<int>|null $lineMap
     */
    protected function tryParseFootnoteDefinition(array $lines, int $start, ?Node $parent = null, ?array $lineMap = null): ?int
    {
        $line = $lineMap === null ? $start : ($lineMap[$start] ?? -1);
        $groups = $parent !== null && $line === $this->blockLine ? $this->blockGroups : [];
        $attached = $this->pendingAttributes !== [];
        $before = $parent === null ? 0 : count($parent->getChildren());
        $text = ltrim($lines[$start], " \t");
        $isNote = str_starts_with($text, '[^') && preg_match('/^\[\^([^\]]+)\]:/', $text, $matches) === 1;
        if ($isNote) {
            $this->noteStack[] = StringUtil::normalizeLabel($matches[1]);
        }
        $view = $isNote && $parent !== null ? $this->noteColumns($lines, $start, $lineMap) : null;
        $consumed = $view === null
            ? parent::tryParseFootnoteDefinition($lines, $start, $parent, $lineMap)
            : parent::tryParseFootnoteDefinition($view[0], 0, $parent, $view[1]);
        if ($consumed !== null && $parent !== null) {
            $this->placeNote($parent, $before, $lines[$start], $line);
            $this->pendingAttributes = [];
            $this->pendingAttributeSourceLines = [];
            $this->attributeGroups = [];
            $this->blockGroups = [];
            $this->blockLine = -1;
            $this->recordNote($lines[$start], $groups, $line, $attached);
        }
        if ($isNote) {
            array_pop($this->noteStack);
        }

        return $consumed;
    }

    /**
     * djot.js starts an empty term for a description marker holding only a list marker or reference definition.
     * The PHP library instead makes the marker a term, and gives `: +` a separate continuation meaning. Feed its
     * definition reader the equivalent empty-term block with a nested list; keep a map back to the original lines.
     * A bare marker opens the item's blocks on the next line; the library would read an indented line there as more
     * term text, so the view puts a blank line between them.
     *
     * @param \Djot\Node\Node $parent
     * @param array<string> $lines
     * @param int $start
     * @param array<int>|null $lineMap
     */
    protected function tryParseDjotDefinitionList(Node $parent, array $lines, int $start, ?array $lineMap = null): ?int
    {
        $lines[$start] = (new DjotTermAttributes())->stripLine($lines[$start]);
        $rawBoundary = $this->markerLineRawBoundary($lines, $start, $lineMap);
        if ($rawBoundary !== null) {
            $consumed = $this->parseRawDefinitionBeforeBoundary($parent, $lines, $start, $lineMap, $rawBoundary);

            return $consumed === null ? null : $consumed + $this->continueDefinitionList($parent, $lines, $rawBoundary, $lineMap);
        }
        $region = $this->attributeLines->region($lines, $start, count($lines), null);
        if ($region !== null) {
            [$view, $map] = $this->view($lines, $start, $region[0], $lineMap, $region[1]);

            return $this->tryParseDjotDefinitionListAt($parent, $view, 0, $map);
        }

        return $this->tryParseDjotDefinitionListAt($parent, $lines, $start, $lineMap);
    }

    /**
     * @param \Djot\Node\Node $parent
     * @param array<string> $lines
     * @param int $start
     * @param array<int>|null $lineMap
     */
    private function tryParseDjotDefinitionListAt(Node $parent, array $lines, int $start, ?array $lineMap): ?int
    {
        [$end, $changed] = $this->definitionViewEnd($lines, $start);
        $fenceAt = (new DjotDefinitionFenceBoundary($this->sourceLines))->at($parent, $lines, $start, $end, $lineMap);
        if ($fenceAt !== null) {
            $lines = array_slice($lines, 0, $fenceAt);
            $end = $fenceAt;
        }
        if (!$changed) {
            $columns = $this->descriptionColumns($lines, $start);
            $consumed = $this->oneTermPerItem($parent, parent::tryParseDjotDefinitionList($parent, $columns, $start, $lineMap));

            $this->restoreDefinitionSiblingList($parent, $lines, $start, $consumed, $lineMap);

            return $this->dropDescriptionAttributes($parent, $lines, $start, $consumed);
        }
        $view = [];
        $map = [];
        $origin = [];
        for ($at = $start; $at < $end; $at++) {
            $line = self::definitionViewLine($lines, $start, $at);
            $body = $this->definitionMarkerBody($line, $lines[$at]);
            if (!self::trailingSpaceReferenceTerm($lines[$at]) && preg_match(self::BLOCK_MARKER_LINE, $line, $match) === 1) {
                foreach ([':', '', '  ' . $match[1]] as $replacement) {
                    $view[] = $replacement;
                    $map[] = $lineMap[$at] ?? $at;
                    $origin[] = $at;
                }
            } elseif ($body !== null) {
                foreach ([':', '', '  ' . $body] as $replacement) {
                    $view[] = $replacement;
                    $map[] = $lineMap[$at] ?? $at;
                    $origin[] = $at;
                }
            } elseif (self::bareMarkerAbove($lines, $at)) {
                foreach ([':', ''] as $replacement) {
                    $view[] = $replacement;
                    $map[] = $lineMap[$at] ?? $at;
                    $origin[] = $at;
                }
            } else {
                $view[] = $line;
                $map[] = $lineMap[$at] ?? $at;
                $origin[] = $at;
            }
        }
        $view = $this->descriptionColumns($view, 0);
        $consumed = $this->oneTermPerItem($parent, parent::tryParseDjotDefinitionList($parent, $view, 0, $map));

        $this->restoreDefinitionSiblingList($parent, $lines, $start, $consumed, $lineMap);

        return $this->dropDescriptionAttributes($parent, $lines, $start, $consumed === null ? null : $origin[$consumed - 1] + 1 - $start);
    }

    /**
     * A list after a blank belongs to the enclosing item when it does not reach the description's content column.
     *
     * @param \Djot\Node\Node $parent
     * @param array<string> $lines
     * @param int $start
     * @param int|null $consumed
     * @param array<int>|null $lineMap
     */
    private function restoreDefinitionSiblingList(Node $parent, array $lines, int $start, ?int $consumed, ?array $lineMap): void
    {
        if (!$parent instanceof ListItem || $consumed === null) {
            return;
        }
        $siblingAt = $this->definitionSiblingStart($lines, $start, $consumed, $lineMap);
        if ($siblingAt === null) {
            return;
        }
        $children = $parent->getChildren();
        $definitions = $children[array_key_last($children)] ?? null;
        if (!$definitions instanceof DefinitionList) {
            return;
        }
        $ownership = new DjotDefinitionSiblingOwnership($this->sourceLines, $this->djotLists);
        $inner = $ownership->move($parent, $definitions, $lineMap[$start] ?? $start, $lineMap[$siblingAt] ?? $siblingAt);
        if ($inner !== null && $ownership->isLoose($lineMap[$siblingAt] ?? $siblingAt)) {
            $this->movedDefinitionLists[] = $inner;
        }
    }

    /**
     * @param array<string> $lines
     * @param int $start
     * @param int $consumed
     * @param array<int>|null $lineMap
     */
    private function definitionSiblingStart(array $lines, int $start, int $consumed, ?array $lineMap): ?int
    {
        $opener = $this->sourceLines[$lineMap[$start] ?? $start] ?? $lines[$start];
        $outer = $this->djotLists->parseListItemMarker(ltrim($opener, " \t"));
        if ($outer === null || $outer['type'] === ListBlock::TYPE_DEFINITION) {
            return null;
        }
        $description = preg_match('/^:[ \t]+(.+)$/', $outer['content'], $inline) === 1 ? $inline[1] : '';
        if ($this->djotLists->parseListItemMarker($description) !== null) {
            return null;
        }
        $contentColumn = strlen($opener) - strlen($outer['content']);
        $blank = false;
        $deepList = false;
        $fence = null;
        for ($at = $start; $at < $start + $consumed && isset($lines[$at]); $at++) {
            $source = $this->sourceLines[$lineMap[$at] ?? $at] ?? $lines[$at];
            $content = ltrim($source, " \t");
            if ($fence !== null) {
                if ($this->djotFences->isCodeFenceCloser($content, $fence['char'], $fence['length'])) {
                    $fence = null;
                }

                continue;
            }
            $fence = $this->djotFences->parseCodeFenceOpener($content);
            if ($fence !== null) {
                $blank = false;

                continue;
            }
            if (trim($source) === '') {
                $blank = true;

                continue;
            }
            $indent = strspn($source, " \t");
            $marker = $this->djotLists->parseListItemMarker(ltrim($source, " \t"));
            if (($blank || $deepList) && $marker !== null && $marker['type'] !== ListBlock::TYPE_DEFINITION) {
                if ($indent <= $contentColumn) {
                    return $at;
                }
                $deepList = true;
            }
            $blank = false;
        }

        return null;
    }

    /**
     * The library strips up to two spaces from each description line, so a line indented by one column would end up
     * level with deeper lines. In a description with such a line, every indented line gets one more space, and each
     * loses one column net.
     *
     * @param array<string> $lines
     * @param int $start
     *
     * @return array<string>
     */
    private function descriptionColumns(array $lines, int $start): array
    {
        $count = count($lines);
        $from = $start;
        $blank = false;
        $shallow = false;
        for ($at = $start; $at <= $count; $at++) {
            $line = $lines[$at] ?? null;
            $marker = $line !== null && preg_match('/^:(?: |$)/', $line) === 1;
            $ends = $line === null || ($line !== '' && !$marker && !str_contains(" \t", $line[0])
                && ($blank || ($this->opensBlock)($line)));
            if ($marker || $ends) {
                if ($shallow) {
                    for ($i = $from; $i < $at; $i++) {
                        if ($lines[$i] !== '' && $lines[$i][0] === ' ' && trim($lines[$i]) !== '') {
                            $lines[$i] = ' ' . $lines[$i];
                        }
                    }
                }
                if ($ends) {
                    break;
                }
                $from = $at + 1;
                $shallow = false;
                $blank = false;

                continue;
            }
            if (trim($line) === '') {
                $blank = true;

                continue;
            }
            $blank = false;
            $shallow = $shallow || strspn($line, ' ') === 1;
        }

        return $lines;
    }

    /**
     * Normalize a definition-view line while preserving term continuation after a tabbed marker.
     *
     * @param array<string> $lines
     * @param int $start
     * @param int $at
     */
    private static function definitionViewLine(array $lines, int $start, int $at): string
    {
        $line = preg_replace('/^:\t+/', ': ', $lines[$at]) ?? $lines[$at];
        if ($at > $start && preg_match('/^:\t+/', $lines[$at - 1]) === 1) {
            return preg_replace('/^\t/', '  ', $line) ?? $line;
        }

        return $line;
    }

    /**
     * The end of a definition run, including lazy term lines but not a paragraph after a closed marker body.
     *
     * @param array<string> $lines
     * @param int $start
     *
     * @return array{int, bool}
     */
    private function definitionViewEnd(array $lines, int $start): array
    {
        $changed = false;
        $end = $start;
        $lazyTerm = false;
        $closedMarker = false;
        while (isset($lines[$end])) {
            $line = $lines[$end];
            $markerLine = $line !== '' && str_contains(': \t', $line[0]);
            if ($line !== '' && !$markerLine && (!$lazyTerm || ($this->opensBlock)($line))) {
                break;
            }
            $blockMarker = preg_match(self::BLOCK_MARKER_LINE, $line) === 1 || self::bareMarkerAbove($lines, $end);
            $bodyOpener = $this->definitionMarkerBody($line) !== null;
            if (preg_match('/^:\t/', $line) === 1 || $blockMarker || $bodyOpener) {
                $changed = true;
            }
            if ($line === '') {
                $lazyTerm = false;
            } elseif ($line[0] === ':') {
                $closedMarker = preg_match('/^: +\[(?!\^)[^\]]*\]:/', $line) === 1
                    && !self::trailingSpaceReferenceTerm($line);
                $lazyTerm = !$closedMarker && ($bodyOpener || self::bareMarkerAbove($lines, $end)
                    || rtrim($line, " \t") !== ':');
            } elseif (!$closedMarker && str_contains(" \t", $line[0])) {
                $lazyTerm = true;
            }
            $end++;
        }

        return [$end, $changed];
    }

    /**
     * The block that begins directly after a description marker, if any.
     */
    private function definitionMarkerBody(string $line, ?string $original = null): ?string
    {
        if (preg_match('/^:[ \t]+(\S.*)$/', $line, $match) !== 1) {
            return null;
        }

        if (preg_match('/^\{[^{}]*\}$/', $match[1]) === 1) {
            return null;
        }

        if (self::trailingSpaceReferenceTerm($original ?? $line)) {
            return null;
        }

        return ($this->opensBlock)($match[1]) ? $match[1] : null;
    }

    private static function trailingSpaceReferenceTerm(string $line): bool
    {
        return preg_match('/^:\t+\[(?!\^)[^\]]*\]:/', $line) === 1 && rtrim($line, " \t") !== $line;
    }

    /**
     * carve#7402: the library gives an attribute line that ends a description to the description; djot.js reads it as
     * a block attribute group with no block after it in the description, so it is dropped. A line right below content
     * is left to the library.
     *
     * @param \Djot\Node\Node $parent
     * @param array<string> $lines
     * @param int $start
     * @param int|null $consumed
     */
    private function dropDescriptionAttributes(Node $parent, array $lines, int $start, ?int $consumed): ?int
    {
        if ($consumed === null) {
            return null;
        }
        $children = $parent->getChildren();
        $list = $children[array_key_last($children)] ?? null;
        if (!$list instanceof DefinitionList) {
            return $consumed;
        }
        $ends = $this->descriptionAttributeLines($lines, $start, $start + $consumed);
        foreach ($list->getChildren() as $item) {
            $attributes = array_diff_key($item->getAttributes(), ['data-source-line' => true]);
            if (!$item instanceof DefinitionDescription || $attributes === []) {
                continue;
            }
            $at = array_shift($ends);
            $top = $at;
            while ($top !== null && $top > 0 && preg_match(self::ATTRIBUTE_LINE, $lines[$top - 1]) === 1) {
                $top--;
            }
            if ($at === null || $top < 1 || !IndentationHelper::isBlankLine($lines[$top - 1])) {
                continue;
            }
            foreach (array_keys($attributes) as $key) {
                $item->removeAttribute($key);
            }
            $position = $this->groupPosition(ltrim($lines[$at], " \t"), $this->sourceIndex($at));
            if ($position !== null) {
                $this->dropGroups([[...$position, true]]);
            }
        }

        return $consumed;
    }

    /**
     * The last line of each item between `$start` and `$end` when it is an indented attribute line, in order.
     *
     * @param array<string> $lines
     * @param int $start
     * @param int $end
     *
     * @return array<int>
     */
    private function descriptionAttributeLines(array $lines, int $start, int $end): array
    {
        $out = [];
        $last = null;
        for ($k = $start; $k <= $end; $k++) {
            $line = $lines[$k] ?? null;
            if ($k === $end || ($line !== null && str_starts_with($line, ':'))) {
                if ($last !== null && preg_match(self::ATTRIBUTE_LINE, $lines[$last]) === 1) {
                    $out[] = $last;
                }
                $last = null;

                continue;
            }
            if ($line !== null && !IndentationHelper::isBlankLine($line)) {
                $last = $k;
            }
        }

        return $out;
    }

    /**
     * Parse the definition with a synthetic closer so its raw block is empty when ownership ends before the next
     * physical line. The enclosing parser still sees that line and its following source lines.
     *
     * @param \Djot\Node\Node $parent
     * @param array<string> $lines
     * @param int $start
     * @param array<int>|null $lineMap
     * @param int $boundary
     */
    private function parseRawDefinitionBeforeBoundary(
        Node $parent,
        array $lines,
        int $start,
        ?array $lineMap,
        int $boundary,
    ): ?int {
        $opener = $this->djotFences->parseRawBlockOpener(ltrim(substr($lines[$start], 1)));
        if ($opener === null) {
            return null;
        }
        $view = array_slice($lines, $start, $boundary - $start);
        $view[0] = preg_replace('/^:\t+/', ': ', $view[0]) ?? $view[0];
        $view[] = str_repeat($opener['char'], $opener['length']);
        $map = array_slice($lineMap ?? array_keys($lines), $start, $boundary - $start);
        $map[] = -1;
        $consumed = parent::tryParseDjotDefinitionList($parent, $view, 0, $map);
        if ($consumed === null) {
            return null;
        }
        $this->oneTermPerItem($parent, $consumed);

        return $boundary - $start;
    }

    /**
     * carve-php#6989: definition markers from the boundary line on continue the list, as djot.js reads it. Iterative,
     * so a run of marker-line raw definitions does not nest parser calls.
     *
     * @param \Djot\Node\Node $parent
     * @param array<string> $lines
     * @param int $at
     * @param array<int>|null $lineMap
     */
    private function continueDefinitionList(Node $parent, array $lines, int $at, ?array $lineMap): int
    {
        $children = $parent->getChildren();
        $list = $children[array_key_last($children)] ?? null;
        if (!$list instanceof DefinitionList) {
            return 0;
        }
        $from = $at;
        while (preg_match('/^:(?:[ \t]|$)/', $lines[$at] ?? '') === 1) {
            $boundary = $this->markerLineRawBoundary($lines, $at, $lineMap);
            $consumed = $boundary === null
                ? $this->tryParseDjotDefinitionList($parent, $lines, $at, $lineMap)
                : $this->parseRawDefinitionBeforeBoundary($parent, $lines, $at, $lineMap, $boundary);
            if (!$consumed) {
                break;
            }
            $at += $consumed;
            $children = $parent->getChildren();
            $next = $children[array_key_last($children)] ?? null;
            if (!$next instanceof DefinitionList || $next === $list) {
                break;
            }
            foreach ($next->getChildren() as $item) {
                $list->appendChild($item);
            }
            $parent->removeChild($next);
        }

        return $at - $from;
    }

    /**
     * A marker-line definition takes only lines indented past its authored `:` column. The library's normalized
     * two-space test can otherwise pull an enclosing task's line into an open raw fence.
     *
     * @param array<string> $lines
     * @param int $start
     * @param array<int>|null $lineMap
     */
    private function markerLineRawBoundary(array $lines, int $start, ?array $lineMap): ?int
    {
        $line = $lines[$start];
        if (preg_match('/^:[ \t]+(?:`{3,}|~{3,})[ \t]*=\S+[ \t]*$/', $line) !== 1) {
            return null;
        }
        $opener = $this->djotFences->parseRawBlockOpener(ltrim(substr($line, 1)));
        if ($opener === null) {
            return null;
        }
        $sourceIndex = $lineMap[$start] ?? $start;
        $source = self::withoutQuotePrefixes($this->sourceLines[$sourceIndex] ?? '');
        if (!str_ends_with($source, $line)) {
            return null;
        }
        $column = strlen($source) - strlen($line);
        for ($i = $start + 1, $count = count($lines); $i < $count; $i++) {
            $at = $lineMap[$i] ?? $i;
            $original = self::withoutQuotePrefixes($this->sourceLines[$at] ?? '');
            if (
                $original !== '' && !IndentationHelper::isBlankLine($original)
                && strspn($original, " \t") <= $column
            ) {
                return $i;
            }
            if ($this->fencedBlockParser->isCodeFenceCloser($lines[$i], $opener['char'], $opener['length'])) {
                return null;
            }
        }

        return null;
    }

    /**
     * A quote prefix is a container marker, so its columns do not count as definition indentation.
     */
    private static function withoutQuotePrefixes(string $line): string
    {
        return preg_replace('/^(?:[ \t]*>[ \t]?)+/', '', $line) ?? $line;
    }

    /**
     * @param array<string> $lines
     * @param int $at
     */
    private static function bareMarkerAbove(array $lines, int $at): bool
    {
        return preg_match('/^:[ \t]*$/', $lines[$at]) === 1
            && preg_match('/^[ \t]+\S/', $lines[$at + 1] ?? '') === 1;
    }

    /**
     * Each Djot `:` marker starts its own item; the library groups consecutive terms over one description. Give every
     * term that another term follows an empty description of its own.
     */
    private function oneTermPerItem(Node $parent, ?int $consumed): ?int
    {
        if ($consumed === null) {
            return null;
        }
        $children = $parent->getChildren();
        $list = $children[array_key_last($children)] ?? null;
        if (!$list instanceof DefinitionList) {
            return $consumed;
        }
        $items = $list->getChildren();
        $split = [];
        foreach ($items as $index => $item) {
            $split[] = $item;
            if ($item instanceof DefinitionTerm && ($items[$index + 1] ?? null) instanceof DefinitionTerm) {
                $description = new DefinitionDescription();
                $line = $item->getAttribute('data-source-line');
                if ($line !== null) {
                    $description->setAttribute('data-source-line', $line);
                }
                $split[] = $description;
            }
        }
        if (count($split) !== count($items)) {
            $list->removeChildren(array_values($items));
            foreach ($split as $item) {
                $list->appendChild($item);
            }
        }
        self::paragraphTerms($split);

        return $consumed;
    }

    /**
     * As in djot.js, the term is the first paragraph of the item: after a bare `:` and a blank line the library leaves
     * the term empty and puts that paragraph in the description.
     *
     * @param array<\Djot\Node\Node> $items
     */
    private static function paragraphTerms(array $items): void
    {
        foreach ($items as $index => $term) {
            $description = $items[$index + 1] ?? null;
            if (!$term instanceof DefinitionTerm || $term->hasChildren() || !$description instanceof DefinitionDescription) {
                continue;
            }
            $first = $description->getChildren()[0] ?? null;
            if (!$first instanceof Paragraph) {
                continue;
            }
            $description->removeChild($first);
            foreach ($first->getChildren() as $child) {
                $term->appendChild($child);
            }
        }
    }

    /**
     * Where the note the line defines sits among the blocks of its container, for its heading ids (carve#7053).
     */
    private function placeNote(Node $parent, int $before, string $line, int $sourceLine): void
    {
        preg_match('/^\[\^([^\]]+)\]:/', ltrim($line, " \t"), $matches);
        $note = $this->footnotes[StringUtil::normalizeLabel($matches[1] ?? '')] ?? null;
        if (!$note instanceof Footnote) {
            return;
        }
        $placed = $this->notes[$parent] ?? [];
        $placed[] = [$before, $note, $sourceLine];
        $this->notes[$parent] = $placed;
        $owner = $this->noteStack[count($this->noteStack) - 2] ?? null;
        $top = $this->topBlockIndex($parent);
        if ($sourceLine >= 0 && $owner !== null) {
            $this->nestedNotes[] = ['key' => $note->getLabel(), 'parent' => $owner, 'line' => $sourceLine];
        } elseif ($top !== null && $sourceLine >= 0) {
            $this->nestedNotes[] = ['key' => $note->getLabel(), 'before' => $top + 1, 'line' => $sourceLine];
        }
    }

    /**
     * The index among the document's blocks of the top-level block a nested container sits in, or null for the
     * document itself and for a note body.
     */
    private function topBlockIndex(Node $parent): ?int
    {
        $document = $this->document;
        if ($document === null || $parent === $document) {
            return null;
        }
        $node = $parent;
        while (($up = $node->getParent()) !== null && $up !== $document) {
            if ($up instanceof Footnote) {
                return null;
            }
            $node = $up;
        }
        if ($node instanceof Footnote) {
            return null;
        }
        if ($up === $document) {
            foreach (array_values($document->getChildren()) as $index => $child) {
                if ($child === $node) {
                    return $index;
                }
            }

            return null;
        }

        // The top-level block is still being built; it is appended after the blocks the document has.
        return count($document->getChildren());
    }

    /**
     * Records the attribute blocks a footnote definition drops, from the groups pending for it.
     *
     * @param string $line
     * @param array<array{array<string>, array<int>}> $groups
     * @param int $sourceLine The source line index of the definition, or -1.
     * @param bool $attached The library had attributes pending for it.
     */
    private function recordNote(string $line, array $groups, int $sourceLine, bool $attached): void
    {
        preg_match('/^\[\^([^\]]+)\]:/', ltrim($line, " \t"), $matches);
        $this->attachedNotes[StringUtil::normalizeLabel($matches[1] ?? '')] = $attached;
        if ($groups === []) {
            $this->noteDefinitions[] = ['starts' => null, 'line' => $sourceLine + 1];

            return;
        }
        $starts = [];
        foreach ($groups as [$groupLines, $map]) {
            foreach (DjotNoteAttributes::groupBlocks($groupLines) as [$index, $column]) {
                $at = $map[$index] ?? -1;
                if ($at < 0) {
                    continue;
                }
                $local = $groupLines[$index];
                $text = $this->sourceLines[$at] ?? '';
                $shift = str_ends_with($text, $local) ? strlen($text) - strlen($local) : (int)strpos($text, '{') - $column;
                $starts[] = [$at + 1, $shift + $column];
            }
        }
        $this->noteDefinitions[] = ['starts' => $starts, 'line' => $sourceLine + 1];
    }

    /**
     * @param array<string> $lines
     * @param int $start
     */
    private function readBlockAttributes(array $lines, int $start): ?int
    {
        $this->refusedRun = null;
        $line = $lines[$start];
        // djot.js consumes a class with no name as an empty attribute group.
        // The library rejects it as invalid and would emit it as paragraph text.
        if (preg_match('/^\{\.\}[ \t]*$/', $line) === 1) {
            return 1;
        }
        $refusedEnd = (new DjotAttributeOpener())->percentIdRunEnd($line);
        if ($refusedEnd !== null) {
            $this->refusedRun = [$start, 1, $refusedEnd];

            return null;
        }
        if (
            !str_starts_with($line, '{') || preg_match('/^\{\s*\}\s*$/', $line) === 1
            || AttributeParser::findEnd($line) !== null || DjotAttributeOpener::quotedIdEnd($line, 0) !== null
        ) {
            return $this->readOddKeys([$line]) ?? parent::tryParseBlockAttributes($lines, $start);
        }
        $count = count($lines);
        for ($i = $start + 1; $i < $count; $i++) {
            if (preg_match('/^[ \t]/', $lines[$i]) !== 1 || IndentationHelper::isBlankLine($lines[$i])) {
                break;
            }
            if (preg_match('/\}\s*$/', $lines[$i]) === 1) {
                $run = [$line, ...array_map(ltrim(...), array_slice($lines, $start + 1, $i - $start))];
                $consumed = DjotAttributeOpener::closes($run)
                    ? $this->readOddKeys($run) ?? parent::tryParseBlockAttributes($lines, $start)
                    : null;
                if ($consumed === null) {
                    $this->refusedRun = [$start, $i - $start + 1];
                }

                return $consumed;
            }
        }
        $this->refusedRun = [$start, $i - $start];

        return null;
    }

    /**
     * @param \Djot\Node\Node $parent
     * @param array<string> $lines
     * @param int $start
     * @param array<int, int>|null $lineMap
     * @param string|null $firstLine
     */
    protected function tryParseParagraph(Node $parent, array $lines, int $start, ?array $lineMap = null, ?string $firstLine = null): int
    {
        if ($this->refusedRun !== null && $this->refusedRun[0] === $start && $this->inlineParser instanceof DjotInlineParser) {
            $this->inlineParser->withoutAttributesInLines($this->refusedRun[1], $this->refusedRun[2] ?? null);
        }
        $this->refusedRun = null;

        $this->readingParagraph = true;
        try {
            return parent::tryParseParagraph($parent, $lines, $start, $lineMap, $firstLine);
        } finally {
            $this->readingParagraph = false;
        }
    }
}
