<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use Djot\Node\Block\Comment;
use Djot\Node\Block\ListBlock;
use Djot\Node\Block\Table;
use Djot\Node\Document;
use Djot\Node\Node;
use Djot\Parser\Utility\AttributeParser;
use Djot\Parser\Utility\IndentationHelper;

/**
 * A cohesive part of the Djot block parser.
 *
 * @internal
 */
trait DjotBlockLists
{
    use DjotTaskListView;

    /**
     * Djot treats a tab after the caption marker as its separating space. The library's caption parser only accepts
     * a literal space, so hand it the equivalent marker line while preserving its usual host and inline handling.
     * djot.js also drops further blanks before the caption text, which the library keeps.
     *
     * @param \Djot\Node\Node $parent
     * @param array<string> $lines
     * @param int $start
     */
    protected function tryParseCaption(Node $parent, array $lines, int $start): ?int
    {
        if (($lines[$start][0] ?? '') !== '^' || !in_array($lines[$start][1] ?? '', [' ', "\t"], true)) {
            return null;
        }
        $children = $parent->getChildren();
        $comments = self::captionComments($children);
        $table = $children[count($children) - count($comments) - 1] ?? null;
        if (!$table instanceof Table || $table->hasCaption()) {
            // Only a table with an empty caption slot owns this line. Otherwise it begins paragraph text.
            return null;
        }
        if (preg_match('/^\^[ \t]+/', $lines[$start], $lead) === 1) {
            $lines[$start] = '^ ' . substr($lines[$start], strlen($lead[0]));
        }
        // Djot ignores indentation before each caption continuation; only whitespace after inline content survives.
        for ($offset = $start + 1; isset($lines[$offset]) && trim($lines[$offset]) !== ''; $offset++) {
            $lines[$offset] = ltrim($lines[$offset], " \t");
            if (str_starts_with($lines[$offset], '|')) {
                // A pipe row inside a caption is text; the library otherwise stops and opens another table.
                $lines[$offset] = '\\' . $lines[$offset];
            }
        }

        $parent->removeChildren($comments);
        $this->readingCaption = true;
        try {
            return parent::tryParseCaption($parent, $lines, $start);
        } finally {
            $this->readingCaption = false;
            foreach ($comments as $comment) {
                $parent->appendChild($comment);
            }
        }
    }

    /**
     * djot.js leaves comments between a table and its caption without changing the table host.
     *
     * @param array<\Djot\Node\Node> $children
     *
     * @return list<\Djot\Node\Block\Comment>
     */
    private static function captionComments(array $children): array
    {
        $comments = [];
        for ($index = count($children) - 1; $index >= 0 && $children[$index] instanceof Comment; $index--) {
            $comments[] = $children[$index];
        }

        return array_reverse($comments);
    }

    /**
     * The dependency's percent fence is an extension, not a Djot comment. It must remain paragraph text so it
     * neither hides a table's caption boundary nor interrupts an orphan caption's continuation.
     *
     * @param \Djot\Node\Node $parent
     * @param array<string> $lines
     * @param int $start
     */
    protected function tryParseFencedComment(Node $parent, array $lines, int $start): ?int
    {
        return null;
    }

    private static function isCaretLine(string $line): bool
    {
        return ($line[0] ?? '') === '^' && in_array($line[1] ?? '', [' ', "\t"], true);
    }

    /**
     * A caret line stays inside an open paragraph in Djot. Outside one, it ends the current block and reaches the
     * caption parser, which keeps only table captions.
     *
     * @param string $line
     * @param array<string>|null $lines
     * @param int $index
     */
    protected function startsNewBlock(string $line, ?array $lines = null, int $index = -1): bool
    {
        if (self::isCaretLine($line)) {
            return !$this->readingParagraph && !$this->readingCaption;
        }
        if (str_starts_with($line, '%%%')) {
            return false;
        }

        return parent::startsNewBlock($line, $lines, $index);
    }

    /**
     * djot.js ends a list at an unindented line that opens an attribute block left open on that line; the library
     * reads it as lazy text of the item.
     *
     * @param \Djot\Node\Node $parent
     * @param array<string> $lines
     * @param int $start
     * @param array<int, int>|null $lineMap
     */
    protected function tryParseList(Node $parent, array $lines, int $start, ?array $lineMap = null): ?int
    {
        // Djot permits a destination glued to the colon. Do this after recognizing a list opener so code and raw
        // blocks retain their literal source, but before the library decides whether its marker line is a paragraph.
        $opener = preg_replace(
            '/\A([ \t]*(?:[-*+](?: \[[ xX]\])?|\(?(?:\d+|[A-Za-z]+)[.)]) [ \t]*\[[^\]\r\n]+\]:)(?=\S)/',
            '$1 ',
            $lines[$start],
        ) ?? $lines[$start];
        // An assignment copies every line, and this runs for each block.
        if ($opener !== $lines[$start]) {
            $lines[$start] = $opener;
        }
        $marker = $this->listParser->parseListItemMarker(ltrim($lines[$start], " \t"));
        $removed = 0;
        if ($marker !== null && str_starts_with($marker['content'], '{')) {
            $group = (new DjotMarkerAttributeGroup())->join($lines, $lineMap, $start, $marker['content']);
            if ($group !== null) {
                [$lines, $lineMap, $removed] = $group;
                $marker = $this->listParser->parseListItemMarker(ltrim($lines[$start], " \t"));
            }
        }
        $rewrites = [];
        $spacing = null;
        $end = $marker === null ? null : $this->listEnd($lines, $start, $marker, $rewrites, $spacing);
        if ($rewrites !== []) {
            $lines = array_replace($lines, $rewrites);
            $marker = $this->listParser->parseListItemMarker(ltrim($lines[$start], " \t"));
        }
        $region = $marker !== null
            ? $this->attributeLines->region($lines, $start, $end ?? count($lines), $marker)
            : null;
        $end = $region[0] ?? $end;
        if ($end === null) {
            $consumed = $this->parseListTaskView($parent, $lines, $start, $lineMap, $marker);
        } else {
            [$view, $map] = $this->view($lines, $start, $end, $lineMap, $region[1] ?? []);
            $consumed = $this->parseListTaskView($parent, $view, 0, $map, $marker);
        }
        if ($spacing !== null && $consumed !== null && $spacing < $start + $consumed) {
            $children = $parent->getChildren();
            $list = end($children);
            if ($list instanceof ListBlock) {
                $list->setTight(false);
            }
        }

        return $consumed === null ? null : $consumed + $removed;
    }

    /**
     * djot.js does not count a blank before an item opening a nested list, or one inside a fence, as spacing between outer items.
     *
     * @param \Djot\Node\Node $parent
     * @param array<string> $lines
     * @param int $start
     * @param int|null $consumed
     * @param array{content: string}|null $marker
     */
    private function keepNestedStartListTight(Node $parent, array $lines, int $start, ?int $consumed, ?array $marker): ?int
    {
        if ($consumed === null || $marker === null) {
            return $consumed;
        }
        $children = $parent->getChildren();
        $list = end($children);
        if (!$list instanceof ListBlock || !$this->reviewListTightness($list, $lines, $start, $consumed, $marker)) {
            return $consumed;
        }
        $base = strspn($lines[$start], " \t");
        $blank = false;
        $spaced = false;
        $nestedStart = false;
        $inner = $this->nestedMarker($marker['content']);
        $nestedContent = $inner === null ? null : $base + strlen(ltrim($lines[$start])) - strlen($inner['content']);
        [$fence, $paragraph, $owner] = $this->fenceAfter($lines[$start], $marker, false, $base, $base);
        for ($i = $start + 1; $i < $start + $consumed; $i++) {
            if ($this->skipFencedListLine($lines[$i], $fence, $owner)) {
                continue;
            }
            if (IndentationHelper::isBlankLine($lines[$i])) {
                $blank = true;
                $paragraph = false;

                continue;
            }
            $indent = strspn($lines[$i], " \t");
            $item = $this->lineMarker(ltrim($lines[$i], " \t"), $indent <= $base, $marker);
            $base = $this->siblingBase($base, $indent, $item, $marker);
            $nextItem = $indent === $base && $item !== null && $this->listParser->itemMatchesList($marker, $item);
            $inner = $nextItem ? $this->nestedMarker($item['content']) ?? $this->markerBelow($lines, $i, $indent, $item) : null;
            $nextNested = $inner !== null;
            if ($blank && $nestedContent === null && !$nextNested && !($indent > $base && $item !== null)) {
                return $consumed;
            }
            $afterBlank = $blank;
            $spaced = $spaced || $blank;
            $nestedStart = $nestedStart || ($blank && ($nestedContent !== null || $nextNested || $item !== null));
            $blank = false;
            if ($nextItem) {
                $nestedContent = $inner === null ? null : $indent + strlen(ltrim($lines[$i])) - strlen($inner['content']);
            } elseif ($afterBlank && $indent > $base && $item !== null) {
                $nestedContent = $indent + strlen(ltrim($lines[$i])) - strlen($item['content']);
            } elseif ($nestedContent !== null && $indent < $nestedContent) {
                $nestedContent = null;
            }
            // A fence left of the paragraph's item is no lazy line: it closes that item.
            $continues = $indent > $base && $paragraph
                && ($indent > $owner || $this->fencedBlockParser->parseCodeFenceOpener(ltrim($lines[$i], " \t")) === null);
            [$fence, $paragraph, $owner] = $this->fenceAfter($lines[$i], $item, $continues, $base, $owner);
        }
        // A blank line inside a fence is code, so it spaces no items (carve-php#7111).
        if ($nestedStart || !$spaced) {
            $list->setTight(true);
        }

        return $consumed;
    }

    /**
     * The list marker the line below an empty item opens inside it, which djot.js treats like a sublist on the item's
     * marker line.
     *
     * @param array<string> $lines
     * @param int $at
     * @param int $indent
     * @param array{content: string} $item
     *
     * @return array{content: string}|null
     */
    private function markerBelow(array $lines, int $at, int $indent, array $item): ?array
    {
        $below = $lines[$at + 1] ?? '';
        if (trim($item['content']) !== '' || IndentationHelper::getLeadingSpaces($below) <= $indent) {
            return null;
        }
        $marker = $this->nestedMarker(ltrim($below, " \t"));

        return $marker === null ? null : ['content' => ''];
    }

    /**
     * The list marker an item's first line opens inside it; a thematic break such as `- ***` opens none.
     *
     * @param string $content
     *
     * @return array{content: string}|null
     */
    private function nestedMarker(string $content): ?array
    {
        if (preg_match('/\A[ \t]*(?:[-*][ \t]*){3,}\z/', $content) === 1) {
            return null;
        }

        return $this->listParser->parseListItemMarker($content);
    }

    /**
     * The list marker a list line opens. Inside the open list a line that also reads as a thematic break (`- - -`) is
     * its next item, as djot.js tries only item starts there.
     *
     * @param string $text
     * @param bool $outer Whether the line is at or left of the list's column.
     * @param array{content: string} $marker The list's first marker.
     *
     * @return array{content: string}|null
     */
    private function lineMarker(string $text, bool $outer, array $marker): ?array
    {
        $item = $this->nestedMarker($text);
        if ($item !== null || !$outer) {
            return $item;
        }
        $item = $this->listParser->parseListItemMarker($text);

        return $item !== null && $this->listParser->itemMatchesList($marker, $item) ? $item : null;
    }

    /**
     * Like the list parser, a less indented matching marker continues the list at its own column.
     *
     * @param int $base
     * @param int $indent
     * @param array{content: string}|null $item
     * @param array{content: string} $marker
     */
    private function siblingBase(int $base, int $indent, ?array $item, array $marker): int
    {
        return $item !== null && $indent < $base && $this->listParser->itemMatchesList($marker, $item) ? $indent : $base;
    }

    /**
     * A list-looking line inside a code fence is literal content, including a line after a blank. A line at or left of
     * the column of the item holding the fence ends that item, and the fence with it.
     *
     * @param string $line
     * @param array{char: string, length: int, fence: string, info: string, indent: string}|null $fence
     * @param int $owner
     */
    private function skipFencedListLine(string $line, ?array &$fence, int $owner): bool
    {
        if ($fence === null) {
            return false;
        }
        if (!IndentationHelper::isBlankLine($line) && strspn($line, " \t") <= $owner) {
            $fence = null;

            return false;
        }
        if ($this->fencedBlockParser->isCodeFenceCloser(ltrim($line, " \t"), $fence['char'], $fence['length'])) {
            $fence = null;
        }

        return true;
    }

    /**
     * The dependency keeps a parent-column paragraph inside the last nested item after its fence has closed.
     *
     * @param \Djot\Node\Node $parent
     * @param array<string> $lines
     * @param int $start
     * @param int|null $consumed
     */
    private function restoreNestedItemOwnership(Node $parent, array $lines, int $start, ?int $consumed): void
    {
        if ($consumed === null) {
            return;
        }
        $children = $parent->getChildren();
        $list = end($children);
        if (!$list instanceof ListBlock) {
            return;
        }
        DjotNestedItemOwnership::restore($list, $lines, $start, $consumed, $this->listParser);
    }

    /**
     * Lines `$start` to `$end` with their line map and the given attribute lines tagged. A view from `$start`, as
     * slicing from 0 would copy every line above each such block.
     *
     * @param array<string> $lines
     * @param int $start
     * @param int $end
     * @param array<int>|null $lineMap
     * @param array<int, string> $tagged The tag of each attribute line, by index into `$lines`.
     *
     * @return array{array<string>, array<int, int>}
     */
    private function view(array $lines, int $start, int $end, ?array $lineMap, array $tagged): array
    {
        $map = [];
        for ($i = $start; $i < $end; $i++) {
            $map[] = $lineMap === null ? $i : ($lineMap[$i] ?? -1);
        }
        $view = array_slice($lines, $start, $end - $start);

        $tags = [];
        foreach ($tagged as $at => $tag) {
            $tags[$at - $start] = $tag;
        }

        return [$this->attributeLines->tag($view, $tags), $map];
    }

    /**
     * A tagged attribute line opens the item's blocks when the item has no text of its own.
     *
     * @param string $line
     */
    protected function isBlockElementStart(string $line): bool
    {
        if (str_ends_with($line, DjotAttributeLines::TAG)) {
            return true;
        }

        return parent::isBlockElementStart($line);
    }

    /**
     * The line that opens such an attribute block below the list at `$start`, looked for until the list has ended.
     * Collects the item lines whose content is a thematic break, rewritten so the library does not read a sublist, and
     * the lines `DjotSublistLines` moves. djot.js keeps a list at its first item's column, so after a less indented
     * item the list still ends at a line back at that column; the library measures from the less indented item.
     *
     * @param array<string> $lines
     * @param int $start
     * @param array{type: string, content: string} $marker
     * @param array<int, string> $rewrites
     * @param int|null $spacing
     */
    private function listEnd(array $lines, int $start, array $marker, array &$rewrites, ?int &$spacing): ?int
    {
        $base = strspn($lines[$start], " \t");
        $sublist = $this->sublistLines;
        $active = $this->startListItem($lines, $start, $base, $marker, $rewrites);
        $this->listTip->reset();
        $read = $start;
        $resumed = false;
        // djot.js columns: a tab counts as one, unlike in the library.
        $first = $base;
        $low = $first;
        $blank = false;
        $count = count($lines);
        for ($i = $start + 1; $i < $count; $i++) {
            if (IndentationHelper::isBlankLine($lines[$i])) {
                $blank = true;
                if ($active) {
                    $sublist->collectBlank($lines, $i, $rewrites);
                }

                continue;
            }
            if ($blank && $resumed) {
                $spacing ??= $i;
            }
            $resumed = false;
            $indent = strspn($lines[$i], " \t");
            if ($indent > $base) {
                $blank = false;
                if ($active) {
                    $sublist->collect($lines, $i, $indent, $rewrites);
                }

                continue;
            }
            $text = ltrim($lines[$i], " \t");
            if (DjotAttributeOpener::opens($text)) {
                return $i;
            }
            $item = $this->listParser->parseListItemMarker($text);
            $column = strlen($lines[$i]) - strlen($text);
            if ($item !== null ? !$this->listParser->itemMatchesList($marker, $item) : $blank || ($this->opensBlock)($text)) {
                return $column > $low && $column <= $first ? $i : null;
            }
            if ($item === null) {
                if (!$this->listStaysOpen($lines, $read, $i, $active, $resumed)) {
                    return $i;
                }
                if ($this->listTip->lazyAfterEndedFence()) {
                    $rewrites[$i] = str_repeat(' ', $base + 1) . $text;
                }
            } else {
                $low = min($column, $low);
                $active = $this->startListItem($lines, $i, $indent, $item, $rewrites);
            }
            $blank = false;
        }

        return null;
    }

    /**
     * Whether djot.js keeps the list open at line `$to`, reading the lines from `$next` on. Only an unindented line the
     * library would take as lazy text asks, so most lists are never read.
     *
     * @param array<string> $lines
     * @param int $next
     * @param int $to
     * @param bool $resumed
     * @param bool $active
     */
    private function listStaysOpen(array $lines, int &$next, int $to, bool $active, bool &$resumed): bool
    {
        $open = true;
        while ($next <= $to) {
            $open = $this->listTip->read($lines[$next++]);
        }

        if (!$open) {
            return false;
        }
        $resumed = $this->listTip->continuesParagraphAfterCode(ltrim($lines[$to], " \t"));
        if ($active && $this->sublistLines->leavesNoParagraph()) {
            if (!$resumed) {
                return false;
            }
            // The apparent fence belongs to the paragraph. Do not carry it across a later blank.
            $this->sublistLines->resumeParagraph();
        }

        return true;
    }

    /**
     * Records the rewrite of an item line whose content is a thematic break, and starts the item's sublist lines.
     *
     * @param array<string> $lines
     * @param int $at
     * @param int $indent
     * @param array{type: string, content: string} $item
     * @param array<int, string> $rewrites
     *
     * @return bool Whether the item's marker line opens a sublist.
     */
    private function startListItem(array $lines, int $at, int $indent, array $item, array &$rewrites): bool
    {
        $first = $item['content'][0] ?? '_';
        if ($first === '-' || $first === '*') {
            $this->djotLists->collectBreakItem($lines, $at, $item, $rewrites);
        }

        return $this->sublistLines->item($lines[$at], $indent, $item, isset($rewrites[$at]));
    }

    /**
     * djot.js reads a multi-line attribute block only while every later line is indented, and a refused run is a
     * paragraph whose lines read so far take no attributes. The library accepts a closing line at column 0 and reads
     * the refused lines with attributes.
     *
     * @param array<string> $lines
     * @param int $start
     */
    protected function tryParseBlockAttributes(array $lines, int $start): ?int
    {
        $this->settleGroups(false);
        $this->groupSets = false;
        $consumed = $this->readBlockAttributes($lines, $start);
        $this->trackAttributeGroups($lines, $start, $consumed);
        $continues = $start > 0 && $lines[$start - 1] === '' && $this->sourceIndex($start - 1) < 0
            && $this->continuesParagraph($this->sourceIndex($start));
        if ($consumed !== null && !$continues) {
            $this->recordGroup($lines[$start], $this->sourceIndex($start));
        }

        return $consumed;
    }

    /**
     * The library reads a block group only when its first key starts with a letter and its ids are ASCII. Behind an
     * empty comment it reads any key.
     *
     * @param array<string> $run
     */
    private function readOddKeys(array $run): ?int
    {
        $group = implode(' ', $run);
        // djot.js consumes a class with no name; the library emits it as text.
        if (preg_match('/^\{\.\}[ \t]*$/', $group) === 1) {
            return count($run);
        }
        $spelled = DjotAttributeOpener::spellIds($group);
        $odd = $spelled !== $group || preg_match('/^\{\s*[0-9_:-]/', implode("\n", array_slice($run, 0, 2))) === 1;
        if (!$odd || !DjotAttributeOpener::closes($run)) {
            return null;
        }
        if (parent::tryParseBlockAttributes(['{%%' . substr($spelled, 1)], 0) === null) {
            return null;
        }
        array_pop($this->pendingAttributeSourceLines);
        array_push($this->pendingAttributeSourceLines, ...$run);

        return count($run);
    }

    /**
     * The list parser puts a line of its own between an item's lines and an attribute line, which djot.js reads as
     * text of a paragraph the line before opened.
     */
    private function continuesParagraph(int $line): bool
    {
        $text = ltrim($this->sourceLines[$line - 1] ?? '', " \t");

        return $line > 0 && $text !== ''
            && preg_match('/^(?:[-+*:#|{`~>]|[0-9]+[.)]|[a-zA-Z]+[.)][ \t]|\([0-9a-zA-Z]+\))/', $text) !== 1;
    }

    /**
     * The `{` line and column of each dropped group that set a class, id or key, in source order.
     *
     * @return array<array{int, int}>
     */
    public function droppedAttributeGroups(): array
    {
        $out = array_values($this->droppedGroups);
        usort($out, static fn (array $a, array $b): int => $a <=> $b);

        return $out;
    }

    protected function parseAttributeString(string $attrStr): void
    {
        $parsed = AttributeParser::parseOrdered($attrStr);
        $this->groupSets = $this->groupSets || $parsed !== [];
        if (array_filter(array_keys($parsed), is_int(...)) === []) {
            parent::parseAttributeString($attrStr);

            return;
        }
        foreach ($parsed as $key => $value) {
            if ($key === 'class' && isset($this->pendingAttributes['class'])) {
                $this->pendingAttributes['class'] .= ' ' . $value;
            } else {
                $this->pendingAttributes[DjotInlineParser::attributeKey($key)] = $value;
            }
        }
    }

    /**
     * Ends the groups of the innermost body: a block took them when the library still holds attributes, otherwise a
     * blank line dropped them. At the end of the body they are dropped.
     */
    private function settleGroups(bool $taken): void
    {
        $top = array_key_last($this->groupFrames);
        if ($top === null || $this->groupFrames[$top] === []) {
            return;
        }
        if ($taken && $this->pendingAttributes !== []) {
            $this->groupFrames[$top] = [];

            return;
        }
        if (!$taken && $this->pendingAttributes !== []) {
            return;
        }
        $this->dropGroups($this->groupFrames[$top]);
        $this->groupFrames[$top] = [];
    }

    /**
     * @param array<array{int, int, bool}> $groups
     */
    private function dropGroups(array $groups): void
    {
        foreach ($groups as [$line, $column, $sets]) {
            if ($sets) {
                $this->droppedGroups[$line . ':' . $column] = [$line, $column];
            }
        }
    }

    private function recordGroup(string $line, int $sourceIndex): void
    {
        $top = array_key_last($this->groupFrames);
        $position = $this->groupPosition($line, $sourceIndex);
        if ($top !== null && $position !== null) {
            $this->groupFrames[$top][] = [...$position, $this->groupSets];
        }
    }

    /**
     * The one-based source line and byte column of the `{` of the group `$line` of the current body starts.
     *
     * @return array{int, int}|null
     */
    private function groupPosition(string $line, int $sourceIndex): ?array
    {
        if ($sourceIndex < 0) {
            return null;
        }
        $source = $this->sourceLines[$sourceIndex] ?? '';
        $column = str_ends_with($source, $line) ? strlen($source) - strlen($line) + strspn($line, " \t") : strpos($source, '{');

        return [$sourceIndex + 1, $column === false ? 0 : $column];
    }

    /**
     * Records the group read at `$start`, or, when a block opens there, hands the pending groups to it.
     *
     * @param array<string> $lines
     * @param int $start
     * @param int|null $consumed
     */
    private function trackAttributeGroups(array $lines, int $start, ?int $consumed): void
    {
        if ($consumed !== null) {
            $map = [];
            for ($k = $start; $k < $start + $consumed; $k++) {
                $map[] = $this->sourceIndex($k);
            }
            $this->attributeGroups[] = [array_slice($lines, $start, $consumed), $map];

            return;
        }
        $line = $lines[$start];
        $text = ltrim($line, ' ');
        // The library retries an indented attribute line dedented; a comment-only block sets no attribute (0.1).
        if ($text === '' || IndentationHelper::isBlankLine($line) || ($text[0] === '{' && $text !== $line)) {
            return;
        }
        if (str_starts_with($text, '{%') && DjotNoteAttributes::setsNothing(rtrim($text))) {
            return;
        }
        $this->settleGroups(true);
        $this->blockGroups = $this->attributeGroups;
        $this->blockLine = $this->sourceIndex($start);
        $this->attributeGroups = [];
    }

    /**
     * @param \Djot\Node\Node $parent
     * @param array<string> $lines
     * @param int $indent
     * @param array<int>|null $lineMap
     */
    protected function parseBlocks(Node $parent, array $lines, int $indent, ?array $lineMap = null): void
    {
        if ($parent instanceof Document) {
            $this->document = $parent;
        }
        $this->lineMaps[] = $lineMap;
        $this->groupFrames[] = [];
        try {
            parent::parseBlocks($parent, $this->tabColumns(DjotAttributeLines::untag($lines)), $indent, $lineMap);
        } finally {
            array_pop($this->lineMaps);
            $this->dropGroups(array_pop($this->groupFrames));
        }
    }

    /**
     * djot.js counts a tab as one column of indentation, the library as two: leading tabs reach it as spaces.
     * Code and raw blocks read their tabs back from the source.
     *
     * @param array<string> $lines
     *
     * @return array<string>
     */
    private function tabColumns(array $lines): array
    {
        foreach ($lines as $at => $line) {
            $lead = strspn($line, " \t");
            if ($lead > 0 && strcspn($line, "\t") < $lead) {
                $lines[$at] = str_repeat(' ', $lead) . substr($line, $lead);
            }
        }

        return $lines;
    }

    /**
     * A note strips up to two columns from each line, so a line indented by one column would end up level with
     * deeper lines. When the note has such a line, its lines are handed over with a tab in the first column of each
     * indented line, and the library strips one column from all of them. The view ends at an unindented line the note
     * cannot take: one after a blank, or one that opens a block.
     *
     * @param array<string> $lines
     * @param int $start
     * @param array<int>|null $lineMap
     *
     * @return array{array<string>, array<int>}|null The note's lines and their line map, null where none is shallow.
     */
    private function noteColumns(array $lines, int $start, ?array $lineMap): ?array
    {
        $count = count($lines);
        $end = $start + 1;
        $blank = false;
        $shallow = false;
        for (; $end < $count; $end++) {
            $indent = strspn($lines[$end], ' ');
            if (trim($lines[$end]) === '') {
                $blank = true;
            } elseif ($indent === 0 && ($blank || ($this->opensBlock)($lines[$end]))) {
                break;
            } else {
                $blank = false;
                $shallow = $shallow || $indent === 1;
            }
        }
        if (!$shallow) {
            return null;
        }
        $view = [];
        $map = [];
        for ($i = $start; $i < $end; $i++) {
            $line = $lines[$i];
            $view[] = $i > $start && trim($line) !== '' && $line[0] === ' ' ? "\t" . substr($line, 1) : $line;
            $map[] = $lineMap === null ? $i : ($lineMap[$i] ?? -1);
        }

        return [$view, $map];
    }

    /**
     * The document line of line `$index` of the innermost body, or -1.
     */
    private function sourceIndex(int $index): int
    {
        $map = $this->lineMaps[array_key_last($this->lineMaps)] ?? null;

        return $map === null ? $index : ($map[$index] ?? -1);
    }
}
