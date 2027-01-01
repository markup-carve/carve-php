<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use Djot\Node\Block\DefinitionDescription;
use Djot\Node\Block\DefinitionList;
use Djot\Node\Block\DefinitionTerm;
use Djot\Node\Block\Footnote;
use Djot\Node\Block\ListItem;
use Djot\Node\Block\Paragraph;
use Djot\Node\Node;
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
        $consumed = parent::tryParseFootnoteDefinition($lines, $start, $parent, $lineMap);
        if ($consumed !== null && $parent !== null) {
            $this->holdNoteBlanks($lines, $start, $consumed, $lineMap);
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
     * @param \Djot\Node\Node $parent
     * @param array<string> $lines
     * @param int $start
     * @param array<int>|null $lineMap
     */
    protected function tryParseDjotDefinitionList(Node $parent, array $lines, int $start, ?array $lineMap = null): ?int
    {
        // Without a map the library names the first line of the list for each term.
        $lineMap ??= $this->documentMap;
        // The items of this list can hold lists of their own.
        $before = $this->definitionsEnd;
        $open = $this->openDefinitions ?? [];
        $view = $lines;
        $marked = $this->markItemBlocks($view, $start);
        $consumed = $this->oneTermPerItem($parent, parent::tryParseDjotDefinitionList($parent, $view, $start, $lineMap));
        $end = $this->dropDescriptionAttributes($parent, $lines, $start, $consumed);
        foreach ($marked as $at) {
            $this->unmarkSource($this->sourceIndex($at));
        }

        if ($end === null) {
            return null;
        }
        $end += $this->takeMarkerFence($parent, $lines, $start + $end);
        $this->joinDefinitions($before, $open, $parent, $lines, $start, $end);
        $this->definitionsEnd = [$parent, $start + $end];

        return $end;
    }

    /**
     * djot.js compares source columns: a `:` right of the item above it is inside that item, any other is the next one.
     * The library reads every `:` that starts its line as the next item, though the containers of two lines can take
     * different widths off them, such as white space in front of a quote marker. It also ends the list at a `:` inside
     * an item that is not right of the first item; `joinDefinitions()` puts the list that starts there in its place.
     *
     * @param array<string> $lines
     * @param array<int> $lineMap
     *
     * @return array<string>
     */
    private function alignDefinitions(array $lines, array $lineMap): array
    {
        $first = $item = PHP_INT_MAX;
        $started = false;
        $outer = [];
        $indent = 0;
        foreach ($lines as $at => $line) {
            if (preg_match('/\A[ \t]*+:(?:[ \t]|\z)/', $line) !== 1) {
                continue;
            }
            $lead = strspn($line, " \t");
            $column = max(0, strlen($this->sourceLines[$lineMap[$at] ?? -1] ?? '') - strlen($line)) + $lead;
            if (!$started) {
                $started = true;
                $first = $item = $column;
                $indent = $lead;
            } elseif ($column > $item && $column <= $first) {
                if ($this->isTermText($lines[$at - 1])) {
                    // The NUL keeps the library from reading the line as an item.
                    $lines[$at] = "\0" . substr($line, $lead);

                    continue;
                }
                $outer[] = $item;
                $first = $item = $column;
                $indent++;
            } elseif ($outer !== [] && $column <= $outer[array_key_last($outer)]) {
                while ($outer !== [] && $column <= $outer[array_key_last($outer)]) {
                    array_pop($outer);
                }
                $first = $item = $column;
                $indent++;
            }
            $item = min($item, $column);
            $width = $indent + $column - $item;
            if ($lead !== $width) {
                $lines[$at] = str_repeat(' ', $width) . substr($line, $lead);
            }
        }

        return $lines;
    }

    /**
     * Whether the line is a term, which goes on below it, or such a line itself.
     */
    private function isTermText(string $line): bool
    {
        return str_starts_with($line, "\0")
            || (preg_match('/\A[ \t]*+:[ \t]++(?=[^\[ \t])(.*)\z/', $line, $term) === 1 && !$this->isBlockElementStart($term[1]));
    }

    /**
     * @var array{\Djot\Node\Node|null, int} The container of the last definition list, and the line after the list.
     */
    private array $definitionsEnd = [null, 0];

    /**
     * @var non-empty-list<array{\Djot\Node\Block\DefinitionList, int}>|null The last definition list and the lists that are open
     *     in its last items, each with the column of its last item.
     */
    private ?array $openDefinitions = null;

    /**
     * The library ends a definition list at a `:` that its first item does not hold, and opens another list for it. The
     * new list holds items of the list before it, or is inside the last item there.
     *
     * @param array{\Djot\Node\Node|null, int} $end Where the list before it ended.
     * @param array<array{\Djot\Node\Block\DefinitionList, int}> $open
     * @param \Djot\Node\Node $parent
     * @param array<string> $lines
     * @param int $start
     * @param int $consumed
     */
    private function joinDefinitions(array $end, array $open, Node $parent, array $lines, int $start, int $consumed): void
    {
        $children = $parent->getChildren();
        $list = $children[(int)array_key_last($children)] ?? null;
        if (!$list instanceof DefinitionList) {
            $this->openDefinitions = null;

            return;
        }
        $first = $last = $this->textColumnOf($lines, $start);
        for ($at = $start + 1; $at < $start + $consumed; $at++) {
            if (preg_match('/\A[ \t]*+:(?:[ \t]|\z)/', $lines[$at]) === 1) {
                $last = min($last, $this->textColumnOf($lines, $at));
            }
        }
        if ($end !== [$parent, $start]) {
            $open = [];
        }
        do {
            [$before, $column] = array_pop($open) ?? [null, 0];
            $outer = $open[(int)array_key_last($open)][1] ?? null;
        } while ($outer !== null && $first <= $outer);
        if ($before !== null) {
            $parent->removeChild($list);
            $items = $before->getChildren();
            $description = $items[(int)array_key_last($items)] ?? null;
            if ($first <= $column || !$description instanceof DefinitionDescription) {
                foreach ($list->getChildren() as $item) {
                    $before->appendChild($item);
                }
                $list = $before;
            } else {
                $open[] = [$before, $column];
                $description->appendChild($list);
            }
        }
        $open[] = [$list, $last];
        $this->openDefinitions = array_values($open);
    }

    /**
     * A bare marker in a list item owns a fence indented past it on the next line, also where the fence is not indented
     * past the first marker of the definition list.
     *
     * @param \Djot\Node\Node $parent
     * @param array<string> $lines
     * @param int $at The line after the definition list.
     *
     * @return int The number of lines read.
     */
    private function takeMarkerFence(Node $parent, array $lines, int $at): int
    {
        // djot.js reads it so for no item. The import tests expect it for a plain one.
        if (!$parent instanceof ListItem || $parent->isTask() || !isset($lines[$at]) || trim($lines[$at - 1]) !== ':') {
            return 0;
        }
        if ($this->textColumnOf($lines, $at) <= $this->textColumnOf($lines, $at - 1)) {
            return 0;
        }
        $children = $parent->getChildren();
        $items = ($children[(int)array_key_last($children)] ?? null)?->getChildren() ?? [];
        $last = $items[(int)array_key_last($items)] ?? null;

        return $last instanceof DefinitionDescription
            ? $this->tryParseRawBlock($last, $lines, $at) ?? $this->tryParseCodeBlock($last, $lines, $at) ?? 0
            : 0;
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
        $list = $children[(int)array_key_last($children)] ?? null;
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
     * Each Djot `:` marker starts its own item; the library groups consecutive terms over one description. Give every
     * term that another term follows an empty description of its own.
     */
    private function oneTermPerItem(Node $parent, ?int $consumed): ?int
    {
        if ($consumed === null) {
            return null;
        }
        $children = $parent->getChildren();
        $list = $children[(int)array_key_last($children)] ?? null;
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
        // Appended in place: a copy per note is quadratic.
        $this->notes[$parent] ??= [];
        $this->notes[$parent][] = [$before, $note, $sourceLine];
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
     * The column of a line's text in the source, as djot.js compares it, or in the body where the source differs.
     *
     * @param array<string> $lines
     * @param int $at
     */
    private function textColumnOf(array $lines, int $at): int
    {
        $source = $this->sourceLines[$this->sourceIndex($at)] ?? '';
        $text = ltrim($lines[$at], " \t");

        return str_ends_with($source, $text) ? strlen($source) - strlen($text) : strspn($lines[$at], " \t");
    }

    /**
     * @param array<string> $lines
     * @param int $start
     */
    private function attributeRun(array $lines, int $start): DjotAttributeRun
    {
        return DjotAttributeRun::at(
            $lines,
            $start,
            fn (int $at): int => $this->textColumnOf($lines, $at),
            fn (int $at, bool $failed): array => $this->groupBlanks($lines, $start, $at, $failed),
        );
    }

    /**
     * The blank source lines below a line that djot.js reads with the open attribute group, and whether the last of them
     * refuses it: one that does not go past the column of the `{`, or any line with a blank line below it once the group
     * failed. The library cuts such lines off a body.
     *
     * @param array<string> $lines
     * @param int $start
     * @param int $at
     * @param bool $failed
     *
     * @return array{int, bool}
     */
    private function groupBlanks(array $lines, int $start, int $at, bool $failed): array
    {
        $source = $this->sourceIndex($at);
        if ($source < 0) {
            return [0, false];
        }
        $brace = $this->textColumnOf($lines, $start);
        $quotes = substr_count(substr($this->sourceLines[$source] ?? '', 0, $this->textColumnOf($lines, $at)), '>');
        $isBlank = '/\A[ \t]*+(?:>[ \t]*+){' . $quotes . '}\z/';
        for ($count = 1; preg_match($isBlank, $this->sourceLines[$source + $count] ?? 'x') === 1; $count++) {
            $isAboveBlank = trim($this->sourceLines[$source + $count + 1] ?? 'x', " \t") === '';
            if (strlen($this->sourceLines[$source + $count]) <= $brace || ($failed && $isAboveBlank)) {
                return [$count, true];
            }
        }

        return [$count - 1, false];
    }

    /**
     * @param array<string> $lines
     * @param int $start
     */
    private function readBlockAttributes(array $lines, int $start): ?int
    {
        $this->refusedLines = null;
        if (!str_starts_with(ltrim($lines[$start], " \t"), '{')) {
            return null;
        }
        $run = $this->attributeRun($lines, $start);
        for ($blank = 0, $below = $this->sourceIndex($start) + $run->lines; $blank < $run->blanks; $blank++) {
            // djot.js reads the line with the group, so it is no blank line of a list.
            $this->noteBlanks[$below + $blank] = true;
        }
        if (!$run->taken) {
            $this->refusedLines = $run->lines > 0 ? [$start, $run->lines, $run->dedented] : null;

            return null;
        }
        $this->groupSets = $this->groupSets || $run->attributes() !== [];
        $this->pendingAttributes = $run->attributes($this->pendingAttributes);
        array_push($this->pendingAttributeSourceLines, ...array_slice($lines, $start, $run->lines));

        return $run->lines;
    }

    /**
     * @param \Djot\Node\Node $parent
     * @param array<string> $lines
     * @param int $start
     * @param array<int, int>|null $lineMap
     * @param string|null $firstLine
     * @param int $takeLines
     * @param string|null $braceLine
     */
    protected function tryParseParagraph(
        Node $parent,
        array $lines,
        int $start,
        ?array $lineMap = null,
        ?string $firstLine = null,
        int $takeLines = 1,
        ?string $braceLine = null,
    ): int {
        if ($this->refusedLines !== null && $this->refusedLines[0] === $start) {
            [, $count, $dedented] = $this->refusedLines;
            $this->djotInline->withoutAttributesInLines($count);
            // djot.js goes on with the source line from its start, the markers of its containers included.
            if ($dedented) {
                $lines[$start + $count] = $this->sourceLines[$this->sourceIndex($start + $count)] ?? $lines[$start + $count];
            }
        }
        $this->refusedLines = null;

        $this->readingParagraph = true;
        try {
            return parent::tryParseParagraph($parent, $lines, $start, $lineMap, $firstLine, $takeLines, $braceLine);
        } finally {
            $this->readingParagraph = false;
        }
    }
}
