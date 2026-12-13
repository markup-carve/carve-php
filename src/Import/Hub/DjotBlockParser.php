<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use Closure;
use Djot\Node\Block\BlockNode;
use Djot\Node\Block\BlockQuote;
use Djot\Node\Block\CodeBlock;
use Djot\Node\Block\Div;
use Djot\Node\Block\Footnote;
use Djot\Node\Block\Heading;
use Djot\Node\Block\ListBlock;
use Djot\Node\Block\ListItem;
use Djot\Node\Block\RawBlock;
use Djot\Node\Document;
use Djot\Node\Inline\EscapedText;
use Djot\Node\Inline\Image;
use Djot\Node\Inline\Link;
use Djot\Node\Inline\Text;
use Djot\Node\Node;
use Djot\Parser\BlockParser;
use Djot\Parser\ReferenceDefinition;
use Djot\Parser\Utility\IndentationHelper;
use Djot\Renderer\HeadingIdTracker;
use WeakMap;

/**
 * The library block parser with the djot.js autolinks of `DjotInlineParser` and the djot.js list markers of
 * `DjotListParser`.
 *
 * @internal
 */
final class DjotBlockParser extends BlockParser
{
    use DjotBlockLists;
    use DjotListTightness;
    use DjotBlockDefinitions;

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
     * @var array<string, true>
     */
    public array $authoredReferenceKeys = [];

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

    /**
     * @var list<\Djot\Node\Block\ListBlock>
     */
    private array $movedDefinitionLists = [];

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
        $this->movedDefinitionLists = [];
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
        foreach ($this->movedDefinitionLists as $list) {
            $list->setTight(false);
        }
        $this->movedDefinitionLists = [];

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
            (new DjotBlankCodeLines($this->sourceLines))->restore(
                $code,
                $lines,
                $start,
                $consumed,
                $this->sourceIndex(...),
                strspn($lines[$start], ' '),
            );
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

        $sourceLine = $lineMap === null ? $start : ($lineMap[$start] ?? -1);
        $opener = $lines[$start];
        $boundary = (new DjotQuoteBoundary($this->djotFences, $this->djotLists))->end($lines, $start);
        if ($boundary !== null) {
            $map = [];
            foreach (range($start, $boundary - 1) as $at) {
                $map[] = $lineMap === null ? $at : ($lineMap[$at] ?? -1);
            }
            $lines = array_slice($lines, $start, $boundary - $start);
            $lineMap = $map;
            $start = 0;
        }
        $quote = (new DjotQuoteColumns($this->sourceLines, $this->opensBlock))->shift($lines, $start, $lineMap);
        if ($quote === null) {
            $consumed = parent::tryParseBlockQuote($parent, $lines, $start, $lineMap);
        } else {
            $map = [];
            foreach (array_keys($quote) as $at) {
                $map[] = $lineMap === null ? $start + $at : ($lineMap[$start + $at] ?? -1);
            }
            $consumed = parent::tryParseBlockQuote($parent, $quote, 0, $map);
        }
        $this->dropOuterBareQuoteBlank($parent, $opener, $sourceLine, $consumed);

        return $consumed;
    }

    private function dropOuterBareQuoteBlank(Node $parent, string $opener, int $sourceLine, ?int $consumed): void
    {
        if (
            !$parent instanceof ListItem || $consumed === null || $sourceLine < 0
            || preg_match('/^>[ \t]+(.*)$/', $opener, $match) !== 1
            || $this->djotFences->parseCodeFenceOpener($match[1]) === null
            || preg_match('/^[ \t]*>[ \t]*>[ \t]*$/', $this->sourceLines[$sourceLine + 1] ?? '') !== 1
            || strspn($this->sourceLines[$sourceLine + 1], " \t") >= strspn($this->sourceLines[$sourceLine], " \t")
        ) {
            return;
        }
        $children = $parent->getChildren();
        $quote = $children[count($children) - 1] ?? null;
        $code = $quote instanceof BlockQuote ? ($quote->getChildren()[0] ?? null) : null;
        if ($code instanceof CodeBlock && $code->getContent() === "\n") {
            $code->setContent('');
        }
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
        $owner = $item === null ? $base : strspn($line, " \t");
        // Items opened on the same line: the innermost one holds what follows.
        for ($inner = $item === null ? null : $this->nestedMarker($text); $inner !== null; $inner = $this->nestedMarker($text)) {
            $owner = strlen($line) - strlen($text);
            $text = ltrim($inner['content'], " \t");
        }
        $fence = $this->fencedBlockParser->parseCodeFenceOpener($text);

        return [$fence, $fence === null && $text !== '' && !($this->opensBlock)($text), $owner];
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
        $this->authoredReferenceKeys = array_fill_keys(array_keys($this->references), true);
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
            $this->headingLabels = $this->bodyHeadingLabels($node, $tracker);
            // carve#7304: a heading without plain text defines no reference for an empty key.
            unset($out['']);
        }
    }

    /**
     * A heading in a footnote is a Djot reference, but it does not shadow a Carve reference in the body.
     *
     * @return list<string>
     */
    private function bodyHeadingLabels(Node $node, HeadingIdTracker $tracker): array
    {
        $labels = [];
        foreach ($node->getChildren() as $child) {
            if ($child instanceof Footnote) {
                continue;
            }
            if ($child instanceof Heading) {
                $plain = $tracker->getPlainText($child);
                $labels[] = preg_replace('/\s+/', ' ', trim($plain)) ?? $plain;
            } else {
                array_push($labels, ...$this->bodyHeadingLabels($child, $tracker));
            }
        }

        return $labels;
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

        $collapsed = $node->getReferenceLabel() === '';

        return [$collapsed && $node instanceof Link ? $this->escapedCollapsedKey($node, $key) : $key, $collapsed];
    }

    /**
     * The Djot library drops escapes from a collapsed label's key. Carve keeps them in the key.
     */
    private function escapedCollapsedKey(Link $node, string $key): string
    {
        $source = '';
        $escaped = false;
        foreach ($node->getChildren() as $child) {
            if (!$child instanceof Text && !$child instanceof EscapedText) {
                return $key;
            }
            if ($child instanceof EscapedText) {
                $source .= '\\';
                $escaped = true;
            }
            $source .= $child->getContent();
        }

        return $escaped && preg_replace('/\\\\(.)/u', '$1', $source) === $key ? $source : $key;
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
     * @var array{0: int, 1: int, 2?: int}|null The start line, line count and optional byte end of the refused run.
     */
    private ?array $refusedRun = null;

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
     * @var array<array<int>|null> The line map of each open container body.
     */
    private array $lineMaps = [];
}
