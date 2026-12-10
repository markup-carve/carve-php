<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use Closure;
use Djot\Node\Block\BlockNode;
use Djot\Node\Block\CodeBlock;
use Djot\Node\Block\Comment;
use Djot\Node\Block\DefinitionDescription;
use Djot\Node\Block\DefinitionList;
use Djot\Node\Block\DefinitionTerm;
use Djot\Node\Block\Div;
use Djot\Node\Block\Footnote;
use Djot\Node\Block\ListBlock;
use Djot\Node\Block\Paragraph;
use Djot\Node\Block\RawBlock;
use Djot\Node\Block\Table;
use Djot\Node\Document;
use Djot\Node\Inline\Image;
use Djot\Node\Inline\Link;
use Djot\Node\Node;
use Djot\Parser\BlockParser;
use Djot\Parser\ReferenceDefinition;
use Djot\Parser\Utility\AttributeParser;
use Djot\Parser\Utility\IndentationHelper;
use Djot\Renderer\HeadingIdTracker;
use Djot\Util\StringUtil;
use WeakMap;

/**
 * The library block parser with the djot.js autolinks of `DjotInlineParser` and the djot.js list markers of
 * `DjotListParser`.
 *
 * @internal
 */
final class DjotBlockParser extends BlockParser
{
    /**
     * The library records an anchor before the inline parser corrects an escaped space in its destination.
     */
    public function correctLastAnchorLink(string $before, string $after): void
    {
        $last = array_key_last($this->anchorLinks);
        if ($last !== null && $this->anchorLinks[$last]['fragment'] === $before) {
            $this->anchorLinks[$last]['fragment'] = $after;
        }
    }

    /**
     * @var \WeakMap<\Djot\Node\Inline\Link|\Djot\Node\Inline\Image, string> The reference label of each reference link and image.
     */
    private WeakMap $labels;

    /**
     * @var \WeakMap<\Djot\Node\Inline\Link|\Djot\Node\Inline\Image, string> The class a reference link or image carries itself.
     */
    private WeakMap $ownClasses;

    /**
     * Each footnote definition in source order, a replaced one included (carve-js#5833, carve#7238): the one-based
     * source line and byte column of each attribute block pending for it, or null when no group was, and its own
     * one-based line.
     *
     * @var array<array{starts: array<array{int, int}>|null, line: int}>
     */
    public array $noteDefinitions = [];

    /**
     * Whether the last definition of some label kept attributes the library hands to it.
     */
    public bool $noteAttributesKept = false;

    /**
     * @var string An indented line of one attribute group, as the library reads one that ends a description.
     */
    private const ATTRIBUTE_LINE = '/^[ \t]+\{[^{}]+\}\s*$/';

    /**
     * @var string A description marker line that holds only a list marker or a reference definition.
     */
    private const BLOCK_MARKER_LINE = '/^: +(?|([-*+]|[0-9]+[.)]) *|(\[(?!\^)[^\]]*\]:[ \t]*+[^ \t]*+)[ \t]*+)$/';

    /**
     * @var array<string> The label of each heading's implicit reference.
     */
    public array $headingLabels = [];

    /**
     * @var array<string, bool> Per label, whether its last definition had attributes attached.
     */
    private array $attachedNotes = [];

    /**
     * The attribute groups read since the last block opened, blank lines included as in djot.js: their lines as the
     * body reads them and the source line index of each (carve#7238).
     *
     * @var array<array{array<string>, array<int>}>
     */
    private array $attributeGroups = [];

    /**
     * The groups pending when the block at source line `$blockLine` opened.
     *
     * @var array<array{array<string>, array<int>}>
     */
    private array $blockGroups = [];

    private int $blockLine = -1;

    private bool $readingParagraph = false;

    private bool $readingCaption = false;

    /**
     * @var array<array{key: string, before?: int, parent?: string, line: int}> The place of each note a nested container defines.
     */
    private array $nestedNotes = [];

    /**
     * The definitions whose bodies the library is currently parsing, outermost first.
     *
     * @var array<string>
     */
    private array $noteStack = [];

    private ?Document $document = null;

    /**
     * @var array<array{key: string, before: int}> The authored place of each top-level definition among Djot blocks.
     */
    public array $notePositions = [];

    private ?string $spaceMarker = null;

    /**
     * @var \WeakMap<\Djot\Node\Node, array<array{0: int, 1: \Djot\Node\Block\Footnote, 2: int}>> Each note by its container.
     */
    private WeakMap $notes;

    private DjotInlineParser $djotInline;

    private DjotFencedBlockParser $djotFences;

    /**
     * @var \Closure(string): bool
     */
    private Closure $opensBlock;

    private DjotAttributeLines $attributeLines;

    private DjotListParser $djotLists;

    private DjotSublistLines $sublistLines;

    private DjotListTip $listTip;

    public function __construct()
    {
        parent::__construct();
        $this->inlineParser = $this->djotInline = new DjotInlineParser($this);
        $this->fencedBlockParser = $this->djotFences = new DjotFencedBlockParser();
        $this->tableParser = new DjotTableParser();
        // The library's own test for a line that ends a list instead of continuing its paragraph.
        $this->opensBlock = Closure::bind(fn (string $line): bool => $this->opensBlock($line), $this, BlockParser::class);
        $this->listParser = $this->djotLists = new DjotListParser($this->opensBlock);
        $this->attributeLines = new DjotAttributeLines($this->djotLists, $this->opensBlock);
        $this->sublistLines = new DjotSublistLines($this->djotLists, $this->fencedBlockParser, $this->opensBlock);
        $this->listTip = new DjotListTip($this->djotLists, $this->fencedBlockParser);
        $this->labels = new WeakMap();
        $this->ownClasses = new WeakMap();
        $this->notes = new WeakMap();
        $this->notePositions = [];
    }

    /**
     * The Djot reference importer treats abbreviation-looking lines as text. The library's extension collects them
     * before block parsing, then omits them from the document, so neither step applies to Djot import.
     *
     * @param array<string> $lines
     */
    protected function extractAbbreviations(array $lines): void
    {
    }

    /**
     * Let the paragraph parser keep abbreviation-looking lines as text.
     *
     * @param array<string> $lines
     * @param int $start
     */
    protected function tryParseAbbreviationDefinition(array $lines, int $start): ?int
    {
        return null;
    }

    /**
     * djot.js lets a reference link's own class replace the class of its definition, as every other key does; the
     * library joins the two.
     */
    public function parse(string $input): Document
    {
        $this->notes = new WeakMap();
        $this->djotInline->attributeIds = new WeakMap();
        $this->djotInline->emptyReferenceSources = new WeakMap();
        $this->noteDefinitions = [];
        $this->attachedNotes = [];
        $this->attributeGroups = [];
        $this->blockGroups = [];
        $this->blockLine = -1;
        $this->nestedNotes = [];
        $this->noteStack = [];
        $this->document = null;
        $this->headingLabels = [];
        $this->groupFrames = [];
        $this->droppedGroups = [];
        $this->noteIdsApplied = false;
        $document = parent::parse($input);
        $this->document = null;
        $this->applyNoteIds($document);
        $this->notePositions = $this->positions($document);
        $this->noteAttributesKept = $this->keptAttributes();
        $this->attachedNotes = [];
        $this->notes = new WeakMap();
        foreach ($this->ownClasses as $node => $class) {
            $node->setAttribute('class', $class);
        }
        $this->ownClasses = new WeakMap();
        if ($this->spaceMarker !== null) {
            DjotCommentSpaces::mark($document, $this->spaceMarker);
        }
        $this->loosenListsAfterClosedDivs($document);

        return $document;
    }

    /**
     * @param \Djot\Node\Node $parent
     * @param array<string> $lines
     * @param int $start
     */
    protected function tryParseCodeBlock(Node $parent, array $lines, int $start): ?int
    {
        $consumed = parent::tryParseCodeBlock($parent, $lines, $start);
        if ($consumed === null) {
            return null;
        }
        $children = $parent->getChildren();
        // array_key_last, not end(): end() moves the pointer and copies the shared array on every block.
        $code = $children[array_key_last($children)] ?? null;
        if ($code instanceof CodeBlock) {
            $columns = new DjotFenceColumn($this->sourceLines);
            $columns->restore($code, $lines, $start, $consumed, $this->sourceIndex(...));
            $columns->restoreTabs($code, $lines, $start, $consumed, $this->sourceIndex(...));
            $columns->resyncLines($code, $lines, $start, $consumed, $this->sourceIndex(...));
            $opener = $this->djotFences->parseCodeFenceOpener($lines[$start]);
            $last = $start + $consumed - 1;
            $closed = $opener === null || $consumed > 1
                && $this->djotFences->isCodeFenceCloser($lines[$last], $opener['char'], $opener['length']);
            if (!$closed) {
                $columns->keepOwnedBlankLines($code, $lines, $start, $last, $this->sourceIndex(...));
            }
        }

        return $consumed;
    }

    /**
     * @param \Djot\Node\Node $parent
     * @param array<string> $lines
     * @param int $start
     * @param array<int, int>|null $lineMap
     */
    protected function tryParseBlockQuote(Node $parent, array $lines, int $start, ?array $lineMap = null): ?int
    {
        if (!str_starts_with($lines[$start], '>')) {
            return null;
        }

        $quote = (new DjotQuoteColumns($this->sourceLines, $this->opensBlock))->shift($lines, $start, $lineMap);
        if ($quote === null) {
            return parent::tryParseBlockQuote($parent, $lines, $start, $lineMap);
        }
        $map = [];
        foreach (array_keys($quote) as $at) {
            $map[] = $lineMap === null ? $start + $at : ($lineMap[$start + $at] ?? -1);
        }

        return parent::tryParseBlockQuote($parent, $quote, 0, $map);
    }

    /**
     * djot.js reads a `#` run after any indentation: a deeper indented line of the heading's level continues it, and
     * one of another level opens a heading. The library takes such a line as plain text, so it reaches it unindented.
     *
     * @param \Djot\Node\Node $parent
     * @param array<string> $lines
     * @param int $start
     */
    protected function tryParseHeading(Node $parent, array $lines, int $start): ?int
    {
        if (preg_match('/\A[ ]{0,3}(#{1,6})(?: |\z)/', $lines[$start], $opener) !== 1) {
            return parent::tryParseHeading($parent, $lines, $start);
        }
        $count = count($lines);
        for ($i = $start + 1; $i < $count && !IndentationHelper::isBlankLine($lines[$i]); $i++) {
            if (preg_match('/\A([ ]*)((#{1,6})(?: |\z).*)\z/', $lines[$i], $bangs) === 1) {
                $lines[$i] = strlen($bangs[1]) > 3 ? $bangs[2] : $lines[$i];
                if ($bangs[3] !== $opener[1]) {
                    break;
                }

                continue;
            }
            if ($this->startsHeadingBlock($lines[$i])) {
                break;
            }
        }

        return parent::tryParseHeading($parent, $lines, $start);
    }

    /**
     * A raw block loses indentation up to its fence's source column, like a code block.
     *
     * @param \Djot\Node\Node $parent
     * @param array<string> $lines
     * @param int $start
     */
    protected function tryParseRawBlock(Node $parent, array $lines, int $start): ?int
    {
        $fence = $this->parseRawFence($parent, $lines, $start);
        if ($fence === null) {
            return null;
        }
        $consumed = $fence['consumed'];
        $children = $parent->getChildren();
        $raw = $children[array_key_last($children)] ?? null;
        if ($raw instanceof RawBlock) {
            $indent = strspn($lines[$start], " \t");
            if ($indent > 0) {
                $raw->setContent(implode("\n", array_map(
                    static fn (string $line): string => substr($line, min(strspn($line, " \t"), $indent)),
                    explode("\n", $raw->getContent()),
                )));
            }
            $columns = new DjotFenceColumn($this->sourceLines);
            $columns->restore($raw, $lines, $start, $consumed, $this->sourceIndex(...));
            $columns->restoreTabs($raw, $lines, $start, $consumed, $this->sourceIndex(...));
            $columns->resyncLines($raw, $lines, $start, $consumed, $this->sourceIndex(...));
            if (!$fence['closed']) {
                $columns->keepOwnedBlankLines($raw, $lines, $start, $start + $consumed - 1, $this->sourceIndex(...));
            }
        }

        return $consumed;
    }

    /**
     * @param \Djot\Node\Node $parent
     * @param array<string> $lines
     * @param int $start
     *
     * @return array{consumed: int, closed: bool}|null
     */
    private function parseRawFence(Node $parent, array $lines, int $start): ?array
    {
        $fence = $this->djotFences->readRawFence($lines, $start);
        if ($fence === null) {
            return null;
        }
        if (!$fence['closed']) {
            $this->addWarning('Unclosed raw block', $start, 1, true);
        }
        $raw = new RawBlock($fence['content'], $fence['format']);
        $this->applyPendingAttributes($raw);
        $parent->appendChild($raw);

        return ['consumed' => $fence['consumed'], 'closed' => $fence['closed']];
    }

    /**
     * The place of each note among the top-level blocks. A note a list or quote defines sits after that top-level
     * block, as carve-js places it by its source offset (carve#7238).
     *
     * @return array<array{key: string, before: int}>
     */
    private function positions(Document $document): array
    {
        $placed = [];
        foreach ($this->notes[$document] ?? [] as [$before, $note, $line]) {
            $placed[] = ['key' => $note->getLabel(), 'before' => $before, 'line' => $line];
        }
        if ($this->nestedNotes !== []) {
            array_push($placed, ...$this->nestedNotes);
            usort($placed, static fn (array $a, array $b): int => $a['line'] <=> $b['line']);
        }
        $positions = [];
        foreach ($placed as $entry) {
            // A later definition replaces an earlier one in the library; only its final authored place survives.
            $before = $entry['before'] ?? ($positions[$entry['parent'] ?? '']['before'] ?? null);
            if ($before === null) {
                continue;
            }
            unset($positions[$entry['key']]);
            $positions[$entry['key']] = ['key' => NoteKeys::djot($entry['key']), 'before' => $before];
        }
        $this->nestedNotes = [];

        return array_values($positions);
    }

    /**
     * Whether the last definition of some label had attributes attached.
     */
    private function keptAttributes(): bool
    {
        return in_array(true, $this->attachedNotes, true);
    }

    public function markCommentSpaces(?string $marker): self
    {
        $this->spaceMarker = $marker;

        return $this;
    }

    /**
     * djot.js reads the closing fence of a div that is an item's own block as a blank line, so the list is loose when
     * a block other than a sublist follows it, in the same item or the next. The library ignores the fence.
     */
    private function loosenListsAfterClosedDivs(Node $node): void
    {
        foreach ($node->getChildren() as $child) {
            if ($child instanceof BlockNode) {
                $this->loosenListsAfterClosedDivs($child);
            }
        }
        if (!$node instanceof ListBlock || !$node->isTight()) {
            return;
        }
        $afterFence = false;
        foreach ($node->getChildren() as $item) {
            foreach ($item->getChildren() as $block) {
                if ($afterFence && !$block instanceof ListBlock) {
                    $node->setTight(false);

                    return;
                }
                $afterFence = $block instanceof Div && $block->getSource() !== null;
            }
        }
    }

    public function deferReference(Link $node, string $label, int $line, int $column): void
    {
        parent::deferReference($node, $label, $line, $column);
        $this->labels[$node] = $label;
        $class = $node->getAttribute('class');
        if ($class !== null) {
            $this->ownClasses[$node] = $class;
        }
    }

    public function transferDeferredReference(Link $link, Image $image): void
    {
        parent::transferDeferredReference($link, $image);
        if (isset($this->labels[$link])) {
            $this->labels[$image] = $this->labels[$link];
        }
        if (isset($this->ownClasses[$link])) {
            $this->ownClasses[$image] = $this->ownClasses[$link];
        }
    }

    /**
     * Whether the link or image names a reference the document does not define; djot.js renders such an image as
     * `<img>` without `alt` and `src`.
     */
    public function hasUndefinedReference(Link|Image $node): bool
    {
        return isset($this->labels[$node]) && $this->getReference($this->labels[$node]) === null;
    }

    /**
     * The reference key of a reference link, or null for an inline link.
     */
    public function referenceKey(Link|Image $node): ?string
    {
        return $this->labels[$node] ?? null;
    }

    public function emptyReferenceSource(Link|Image $node): ?string
    {
        return $this->djotInline->emptyReferenceSources[$node] ?? null;
    }

    /**
     * The library with the heading labels of `DjotHeadingIdTracker`.
     */
    protected function extractHeadingReferences(Document $document): void
    {
        $this->applyNoteIds($document);
        $tracker = new DjotHeadingIdTracker($this->djotInline, $this->headingIdTransformer);
        $tracker->reserveExplicitIds($document);
        $references = [];
        $this->collectHeadingIds($document, $tracker, $references);
        foreach ($references as $label => $url) {
            if (!isset($this->references[$label])) {
                $this->references[$label] = new ReferenceDefinition($url);
            }
        }
    }

    private bool $noteIdsApplied = false;

    /**
     * Before references resolve, as one to a heading in a note links to the id given here; a document without
     * references gets them after the parse.
     */
    private function applyNoteIds(Document $document): void
    {
        if (!$this->noteIdsApplied) {
            $this->noteIdsApplied = true;
            DjotNoteHeadingIds::apply($document, $this->notes, $this->djotInline);
        }
    }

    /**
     * @param \Djot\Node\Node $node
     * @param \Djot\Renderer\HeadingIdTracker $tracker
     * @param array<string, string> $out
     */
    protected function collectHeadingIds(Node $node, HeadingIdTracker $tracker, array &$out): void
    {
        parent::collectHeadingIds($node, $tracker, $out);
        if ($node instanceof Document) {
            $this->headingLabels = array_map('strval', array_keys($out));
            // carve#7304: a heading without plain text defines no reference for an empty key.
            unset($out['']);
        }
    }

    /**
     * The key and form of a reference the Djot library leaves without a destination. Its HTML needs the Carve
     * reference carrier, or the HTML importer sees only the link's text.
     *
     * @return array{string, bool}|null
     */
    public function unresolvedReference(Link|Image $node): ?array
    {
        $key = $this->labels[$node] ?? null;
        if ($key === null || $key === '' || $this->getReference($key) !== null) {
            return null;
        }

        return [$key, $node->getReferenceLabel() === ''];
    }

    /**
     * djot.js reads `[label]:url` without a space as a reference definition; the library needs the space. The
     * destination goes on with each line that holds one word starting past the column of the definition's `[`. djot.js
     * compares source columns, which the library no longer has for a definition on a list marker line. Spaces and tabs
     * that end a line are dropped, where djot.js 0.3.2 reads the line as text (carve#7495).
     *
     * @param array<string> $lines
     * @param int $start
     */
    protected function tryParseReferenceDefinition(array $lines, int $start): ?int
    {
        if (preg_match('/\A[ \t]*(\[[^\]]*\]:)[ \t]*+([^ \t]*+)[ \t]*+\z/', $lines[$start], $match) !== 1) {
            return parent::tryParseReferenceDefinition([$lines[$start]], 0);
        }
        $destination = $match[2];
        $column = (int)strpos($this->sourceLines[$this->sourceIndex($start)] ?? '', $match[1]);
        $end = $start + 1;
        while (isset($lines[$end]) && preg_match('/\A[ \t]*+([^ \t]++)[ \t]*+\z/', $lines[$end], $word) === 1) {
            $source = rtrim($this->sourceLines[$this->sourceIndex($end)] ?? '', " \t");
            if (strlen($source) - strlen($word[1]) <= $column) {
                break;
            }
            $destination .= $word[1];
            $end++;
        }

        return parent::tryParseReferenceDefinition([$match[1] . ' ' . $destination], 0) === null ? null : $end - $start;
    }

    /**
     * A pipe in a quoted attribute value does not delimit a Djot table cell.
     *
     * @param \Djot\Node\Node $parent
     * @param array<string> $lines
     * @param int $start
     */
    protected function tryParseTable(Node $parent, array $lines, int $start): ?int
    {
        if (self::quotedAttributeHidesOnlyCellSeparator($lines[$start])) {
            return null;
        }

        return parent::tryParseTable($parent, $lines, $start);
    }

    private static function quotedAttributeHidesOnlyCellSeparator(string $line): bool
    {
        if (!str_contains($line, '`') || !str_contains($line, '"')) {
            return false;
        }
        $count = 0;
        $quotedPipe = false;
        $quoted = false;
        $code = false;
        $attribute = false;
        $escaped = false;
        foreach (str_split($line) as $char) {
            if ($escaped) {
                $escaped = false;
            } elseif ($char === '\\') {
                $escaped = true;
            } elseif ($attribute && $char === '"') {
                $quoted = !$quoted;
                $code = false;
            } elseif ($quoted && $char === '`') {
                $code = !$code;
            } elseif (!$quoted && $char === '{') {
                $attribute = true;
            } elseif (!$quoted && $char === '}') {
                $attribute = false;
            } elseif ($quoted && $code && $char === '|') {
                $quotedPipe = true;
            } elseif ($char === '|') {
                $count++;
            }
        }

        return $quotedPipe && $count < 3;
    }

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
        $rewrites = [];
        $end = $marker === null ? null : $this->listEnd($lines, $start, $marker, $rewrites);
        if ($rewrites !== []) {
            $lines = array_replace($lines, $rewrites);
            $marker = $this->listParser->parseListItemMarker(ltrim($lines[$start], " \t"));
        }
        $region = $marker !== null
            ? $this->attributeLines->region($lines, $start, $end ?? count($lines), $marker)
            : null;
        $end = $region[0] ?? $end;
        if ($end === null) {
            $consumed = parent::tryParseList($parent, $lines, $start, $lineMap);
            $this->restoreNestedItemOwnership($parent, $lines, $start, $consumed);

            return $this->keepNestedStartListTight($parent, $lines, $start, $consumed, $marker);
        }
        [$view, $map] = $this->view($lines, $start, $end, $lineMap, $region[1] ?? []);

        $consumed = parent::tryParseList($parent, $view, 0, $map);
        $this->restoreNestedItemOwnership($parent, $view, 0, $consumed);

        return $this->keepNestedStartListTight($parent, $view, 0, $consumed, $marker);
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
        if (!$list instanceof ListBlock || $list->isTight()) {
            return $consumed;
        }
        $base = IndentationHelper::getLeadingSpaces($lines[$start]);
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
            $indent = IndentationHelper::getLeadingSpaces($lines[$i]);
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
     * The code fence a list line opens, whether it leaves a paragraph open, and the column of the item holding it. A
     * line that continues the item's paragraph is text, whatever it looks like.
     *
     * @param string $line
     * @param array{content: string}|null $item The list marker the line opens.
     * @param bool $continues
     * @param int $base
     * @param int $owner The column of the item holding the open paragraph.
     *
     * @return array{0: array{fence: string, char: string, length: int, info: string, indent: string}|null, 1: bool, 2: int}
     */
    private function fenceAfter(string $line, ?array $item, bool $continues, int $base, int $owner): array
    {
        if ($continues) {
            return [null, true, $owner];
        }
        $text = ltrim($item === null ? $line : $item['content'], " \t");
        $owner = $item === null ? $base : IndentationHelper::getLeadingSpaces($line);
        // Items opened on the same line: the innermost one holds what follows.
        for ($inner = $item === null ? null : $this->nestedMarker($text); $inner !== null; $inner = $this->nestedMarker($text)) {
            $owner = strlen($line) - strlen($text);
            $text = ltrim($inner['content'], " \t");
        }
        $fence = $this->fencedBlockParser->parseCodeFenceOpener($text);

        return [$fence, $fence === null && $text !== '' && !($this->opensBlock)($text), $owner];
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
        if (!IndentationHelper::isBlankLine($line) && IndentationHelper::getLeadingSpaces($line) <= $owner) {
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
     * @param array<int, int>|null $lineMap
     * @param array<int, string> $tagged The tag of each attribute line, by index into `$lines`.
     *
     * @return array{array<string>, array<int>}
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

        return [DjotAttributeLines::tag($view, $tags), $map];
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
     */
    private function listEnd(array $lines, int $start, array $marker, array &$rewrites): ?int
    {
        $base = IndentationHelper::getLeadingSpaces($lines[$start]);
        $sublist = $this->sublistLines;
        $active = $this->startListItem($lines, $start, $base, $marker, $rewrites);
        $this->listTip->reset();
        $read = $start;
        // djot.js columns: a tab counts as one, unlike in the library.
        $first = strspn($lines[$start], " \t");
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
            $indent = IndentationHelper::getLeadingSpaces($lines[$i]);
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
            if ($item === null && (($active && $sublist->leavesNoParagraph()) || !$this->listStaysOpen($lines, $read, $i))) {
                return $i;
            }
            if ($item === null && $this->listTip->lazyAfterEndedFence()) {
                $rewrites[$i] = str_repeat(' ', $base + 1) . $text;
            }
            if ($item !== null) {
                $low = $column < $low ? $column : $low;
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
     */
    private function listStaysOpen(array $lines, int &$next, int $to): bool
    {
        $open = true;
        while ($next <= $to) {
            $open = $this->listTip->read($lines[$next++]);
        }

        return $open;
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
     * @var array{0: int, 1: int}|null The start line and line count of the block attribute run refused last.
     */
    private ?array $refusedRun = null;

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
     * carve#7402: a block attribute group applies only to the next block in its own container. Per open body, the
     * one-based line and byte column of each group read since the last block took them, and whether it sets anything.
     *
     * @var array<array<array{int, int, bool}>>
     */
    private array $groupFrames = [];

    /**
     * @var array<string, array{int, int}> The line and column of each dropped group that set an attribute, by position.
     */
    private array $droppedGroups = [];

    private bool $groupSets = false;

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
        if (str_starts_with($text, '{%') && DjotNoteAttributes::commentOnly(rtrim($text))) {
            return;
        }
        $this->settleGroups(true);
        $this->blockGroups = $this->attributeGroups;
        $this->blockLine = $this->sourceIndex($start);
        $this->attributeGroups = [];
    }

    /**
     * @var array<array<int>|null> The line map of each open container body.
     */
    private array $lineMaps = [];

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
     * djot.js starts an empty term and a list in its description when a description marker holds only a list marker,
     * and an empty term when it holds a reference definition.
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
        if (!$changed) {
            $columns = $this->descriptionColumns($lines, $start);
            $consumed = $this->oneTermPerItem($parent, parent::tryParseDjotDefinitionList($parent, $columns, $start, $lineMap));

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

        return $this->dropDescriptionAttributes($parent, $lines, $start, $consumed === null ? null : $origin[$consumed - 1] + 1 - $start);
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
                && IndentationHelper::getLeadingSpaces($original) <= $column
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
            $this->inlineParser->withoutAttributesInLines($this->refusedRun[1]);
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
