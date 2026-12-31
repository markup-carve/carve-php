<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use Djot\Node\Block\Comment;
use Djot\Node\Block\DefinitionDescription;
use Djot\Node\Block\ListBlock;
use Djot\Node\Block\ListItem;
use Djot\Node\Block\Paragraph;
use Djot\Node\Block\Table;
use Djot\Node\Document;
use Djot\Node\Node;
use Djot\Parser\Utility\IndentationHelper;
use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Import\ImportInputError;
use MarkupCarve\Carve\Import\ImportInputReason;
use MarkupCarve\Carve\Option\ImportFormat;

/**
 * A cohesive part of the Djot block parser.
 *
 * @internal
 */
trait DjotBlockLists
{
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
        $line = ltrim($lines[$start], " \t");
        if (!self::isCaretLine($line)) {
            return null;
        }
        $children = $parent->getChildren();
        $comments = self::captionComments($children);
        $table = $children[count($children) - count($comments) - 1] ?? null;
        if (!$table instanceof Table || $table->hasCaption()) {
            // Only a table with an empty caption slot owns this line. Otherwise it begins paragraph text.
            return null;
        }
        $lines[$start] = '^ ' . ltrim(substr($line, 1), " \t");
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
        // The library needs a space after the colon of a definition, and reads a row with an open cell as text. It passes
        // no lines for a line that its container no longer holds; inside a paragraph both are text.
        if (
            $lines === null && !$this->readingParagraph && !$this->readingCaption
            && preg_match('/\A[ \t]*(?:\[[^\]]*\]:[^ \t]+|\|.*\|)[ \t]*\z/', $line) === 1
        ) {
            return true;
        }

        return parent::startsNewBlock($line, $lines, $index);
    }

    /**
     * djot.js has no line blocks.
     *
     * @param \Djot\Node\Node $parent
     * @param array<string> $lines
     * @param int $start
     */
    protected function tryParseLineBlock(Node $parent, array $lines, int $start): ?int
    {
        return null;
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
        $scanned = $this->scanned[(int)array_key_last($this->scanned)] ?? $lines;
        // A moved line that starts a list here is no part of the list that moved it.
        $lines = $scanned[$start] === $lines[$start] ? $scanned : $lines;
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

        $consumed = parent::tryParseList($parent, $lines, $start, $lineMap);
        if ($consumed !== null) {
            $children = $parent->getChildren();
            $list = $children[array_key_last($children)] ?? null;
            $this->tightenList($list);
            if ($list instanceof ListBlock && $list->getListType() === ListBlock::TYPE_TASK) {
                DjotTaskQuoteParagraphs::join($list, $this->endsMarkerFence(...));
            }
        }

        return $consumed;
    }

    private function endsMarkerFence(ListItem $item, Paragraph $paragraph): bool
    {
        $line = $this->itemBody($item)['line'] ?? -1;

        return $this->djotInline->firstLine($paragraph) === $line + 1
            && preg_match('/[-*+] \[[ xX]\][ \t]+>/', $this->sourceLines[$line] ?? '') === 1;
    }

    /**
     * djot.js reads a multi-line attribute block only while every later line is indented, and a refused run is a
     * paragraph whose lines read so far take no attributes. The library accepts a closing line at column 0 and reads
     * the refused lines with attributes.
     *
     * @param array<string> $lines
     * @param int $start
     * @param array<string>|null $rawLines
     * @param array<int, int>|null $lineMap
     */
    protected function tryParseBlockAttributes(array $lines, int $start, ?array $rawLines = null, ?array $lineMap = null): ?int
    {
        $this->bodyStarts[(int)array_key_last($this->bodyStarts)][$start] = true;
        if ($rawLines === null && $lines[$start][0] !== '{' && ltrim($lines[$start], " \t")[0] === '{') {
            // The library asks again for an indented group.
            return null;
        }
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
        if ($text === '' || IndentationHelper::isBlankLine($line)) {
            return;
        }
        // A comment-only block sets no attribute (0.1).
        if (str_starts_with($text, '{%') && DjotNoteAttributes::setsNothing(rtrim($text))) {
            return;
        }
        $this->settleGroups(true);
        $this->blockGroups = $this->attributeGroups;
        $this->blockLine = $this->sourceIndex($start);
        $this->attributeGroups = [];
    }

    /**
     * @var array<int, string> The document lines with the tabs of their container markers.
     */
    private array $codeLines = [];

    /**
     * @return array<string>
     */
    protected function splitLines(string $input): array
    {
        $lines = array_values(parent::splitLines($input));
        $this->openGroups = DjotAttributeLines::open($lines);
        $this->blockMark = $this->newBlockMark($input, $lines);
        $this->djotTables->marked = [];

        $this->hasItemDefinitions = preg_match('/(?:[-+*.)]|\[[ xX]\])[ \t]++:(?:[ \t]|$)/m', $input) === 1;
        $this->spacedLines = [];
        $this->codeLines = DjotAttributeLines::tag($lines);

        $spaced = str_contains($input, "\t") ? $this->spaceQuotes($this->codeLines) : $this->codeLines;
        $this->documentMap = $this->spacedLines === [] ? null : array_keys($lines);

        return $spaced;
    }

    /**
     * An item that starts with an attribute group is read as blocks, which tell a refused group. The library wants one
     * character in all of a thematic break, no white space behind a `>`, and no end of a table row.
     *
     * @param string $line
     */
    protected function isBlockElementStart(string $line): bool
    {
        if (str_starts_with($line, '>')) {
            return $line === '>' || $line[1] === ' ' || $line[1] === "\t";
        }
        if (str_starts_with($line, '|')) {
            return $this->djotTables->isTableRow($line);
        }

        return str_starts_with($line, '{') || $this->opensIndentedGroup($line) || parent::isBlockElementStart($line)
            || preg_match('/\A(?:[-*][ \t]*+){3,}+\z/', $line) === 1;
    }

    /**
     * The library passes the line below a term with its white space, and knows an open group there only without it.
     */
    private function opensIndentedGroup(string $line): bool
    {
        $text = ltrim($line, " \t");

        return str_starts_with($text, '{')
            && !in_array(DjotAttributeOpener::advance('scan', $text . "\n", 1)[0], ['done', 'fail'], true);
    }

    /**
     * @param \Djot\Node\Node $parent
     * @param array<string> $lines
     * @param int $indent
     * @param array<int>|null $lineMap
     *
     * @throws \MarkupCarve\Carve\Import\ImportInputError
     */
    protected function parseBlocks(Node $parent, array $lines, int $indent, ?array $lineMap = null): void
    {
        if ($parent instanceof Document) {
            $this->document = $parent;
        }
        if ($parent instanceof DefinitionDescription && str_ends_with($lines[0] ?? '', $this->blockMark)) {
            $lines[0] = substr($lines[0], 0, -strlen($this->blockMark));
            $this->unmarkSource($lineMap[0] ?? -1);
        }
        // The library writes containers past its limit as text, which the tree limit (C2-A-171) would never see.
        if (count($this->lineMaps) >= Tables::BLOCK_DEPTH && trim(implode('', $lines)) !== '') {
            throw new ImportInputError(
                ImportFormat::Djot,
                ImportInputReason::TooDeep,
                'The input exceeds the nesting limits of a tree (C2-A-171)',
            );
        }
        if ($lineMap !== null) {
            $lines = $this->alignDefinitions($lines, $lineMap);
        }
        $this->lineMaps[] = $lineMap;
        $this->groupFrames[] = [];
        $this->bodyStarts[] = [];
        $this->scanned[] = $this->hasItemDefinitions ? $this->scannedLines($lines) : null;
        try {
            parent::parseBlocks($parent, $lines, $indent, $lineMap);
        } finally {
            $starts = array_pop($this->bodyStarts);
            if ($parent instanceof ListItem) {
                $this->recordItemBody($parent, $lines, $starts, $lineMap);
            }
            array_pop($this->lineMaps);
            array_pop($this->scanned);
            $this->dropGroups(array_pop($this->groupFrames) ?? []);
        }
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
