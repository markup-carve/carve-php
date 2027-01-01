<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use Djot\Node\Block\BlockNode;
use Djot\Node\Block\CodeBlock;
use Djot\Node\Block\Div;
use Djot\Node\Block\Footnote;
use Djot\Node\Block\Heading;
use Djot\Node\Block\ListBlock;
use Djot\Node\Block\RawBlock;
use Djot\Node\Document;
use Djot\Node\Inline\Image;
use Djot\Node\Inline\Link;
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
    use DjotMarkerDefinitions;
    use DjotDiagnosticReferences;

    /**
     * @var string
     */
    public const REFERENCE_DEFINITION = '/\A[ \t]*(\[[^\]]*\]:)[ \t]*+([^ \t]*+)[ \t]*+\z/';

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
     * @var array<string> The label of each heading's implicit reference.
     */
    public array $headingLabels = [];

    /**
     * @var array<string, bool> Whether the first heading of each label has no authored id.
     */
    private array $generatedHeadings = [];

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

    /**
     * @var array<int, true> The source lines that open an attribute group no line closes before the next blank line.
     */
    private array $openGroups = [];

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

    private ?string $replacementSentinel = null;

    /**
     * @var \WeakMap<\Djot\Node\Node, array<array{0: int, 1: \Djot\Node\Block\Footnote, 2: int}>> Each note by its container.
     */
    private WeakMap $notes;

    private DjotInlineParser $djotInline;

    private DjotTableParser $djotTables;

    public function __construct()
    {
        parent::__construct();
        $this->inlineParser = $this->djotInline = new DjotInlineParser($this);
        $this->fencedBlockParser = new DjotFencedBlockParser();
        $this->tableParser = $this->djotTables = new DjotTableParser();
        $this->listParser = new DjotListParser();
        $this->labels = new WeakMap();
        $this->initDiagnosticReferences();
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
        $this->djotInline->referenceSources = new WeakMap();
        $this->noteDefinitions = [];
        $this->attachedNotes = [];
        $this->attributeGroups = [];
        $this->blockGroups = [];
        $this->blockLine = -1;
        $this->nestedNotes = [];
        $this->noteStack = [];
        $this->noteBlanks = [];
        $this->bodyStarts = [];
        $this->itemBodies = new WeakMap();
        $this->document = null;
        $this->headingLabels = [];
        $this->generatedHeadings = [];
        $this->groupFrames = [];
        $this->droppedGroups = [];
        $this->noteIdsApplied = false;
        $this->definitionsEnd = [null, 0];
        $this->openDefinitions = null;
        $document = parent::parse($input);
        $this->document = null;
        $this->definitionsEnd = [null, 0];
        $this->openDefinitions = null;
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
        $code = $children[(int)array_key_last($children)] ?? null;
        if ($code instanceof CodeBlock) {
            $code->setContent(DjotAttributeLines::untag($code->getContent()));
            $blanks = new DjotCodeLines($this->codeLines);
            $blanks->restore($code, $lines, $start, $consumed, $this->sourceIndex(...), strspn($lines[$start], " \t"));
            $opener = $this->fencedBlockParser->parseCodeFenceOpener($lines[$start]);
            $last = $start + $consumed - 1;
            if (
                $opener !== null
                && ($consumed === 1 || !$this->fencedBlockParser->isCodeFenceCloser($lines[$last], $opener['char'], $opener['length']))
            ) {
                $blanks->keepOwned($code, $lines, $start, $last, $this->sourceIndex(...), count($this->lineMaps) > 2);
            }
        }

        return $consumed;
    }

    /**
     * djot.js keeps the line break before an invalid attribute line that ends a heading; the import reports it.
     *
     * @param \Djot\Node\Node $parent
     * @param array<string> $lines
     * @param int $start
     */
    protected function tryParseHeading(Node $parent, array $lines, int $start): ?int
    {
        $consumed = parent::tryParseHeading($parent, $lines, $start);
        $breaks = $consumed === null ? [] : $this->djotInline->takeHeadingBreaks();
        if ($breaks !== []) {
            $children = $parent->getChildren();
            foreach ($breaks as $break) {
                $children[array_key_last($children)]->appendChild($break);
            }
        }

        return $consumed;
    }

    /**
     * A line that opens an attribute group which no later line of its paragraph closes stays text of the quote above
     * it; the library ends the quote there.
     *
     * @param \Djot\Node\Node $parent
     * @param array<string> $lines
     * @param int $start
     * @param array<int, int>|null $lineMap
     */
    protected function tryParseBlockQuote(Node $parent, array $lines, int $start, ?array $lineMap = null): ?int
    {
        [$at, $isText] = $this->openGroups === [] ? [null, false] : $this->lazyGroup($lines, $start, $lineMap);
        if ($at === null) {
            return parent::tryParseBlockQuote($parent, $lines, $start, $lineMap);
        }
        // A quote ends before a blank line, so a change of its own lines alone does not copy the whole body.
        $end = $at;
        while ($isText && isset($lines[$end]) && !IndentationHelper::isBlankLine($lines[$end])) {
            $end++;
        }
        $quote = array_slice($lines, $start, $end - $start);
        if ($isText) {
            $quote[$at - $start] = "\0" . $lines[$at];
        }
        $map = [];
        for ($line = $start; $line < $end; $line++) {
            $map[] = $lineMap === null ? $line : ($lineMap[$line] ?? -1);
        }

        return parent::tryParseBlockQuote($parent, $quote, 0, $map);
    }

    /**
     * The line that opens such a group, and whether it is text of the quote or ends it.
     *
     * @param array<string> $lines
     * @param int $start
     * @param array<int, int>|null $lineMap
     *
     * @return array{int|null, bool}
     */
    private function lazyGroup(array $lines, int $start, ?array $lineMap): array
    {
        if (!str_starts_with(ltrim($lines[$start], " \t"), '>')) {
            return [null, false];
        }
        for ($at = $start + 1; isset($lines[$at]) && !IndentationHelper::isBlankLine($lines[$at]); $at++) {
            $text = ltrim($lines[$at], " \t");
            if (isset($this->openGroups[$lineMap === null ? $at : ($lineMap[$at] ?? -1)]) && $text[0] === '{') {
                // Below the line of a list item the group is a block after the list.
                if (!$this->isBlockElementStart(ltrim($lines[$at - 1], " \t>"))) {
                    return [$at, true];
                }

                return $this->opensIndentedGroup($text) ? [$at, false] : [null, false];
            }
            if ($text[0] !== '>' && ($this->isBlockElementStart($text) || preg_match('/^\[[^\]]*\]:/', $text) === 1)) {
                return [null, false];
            }
        }

        return [null, false];
    }

    /**
     * djot.js reads a raw block like a code block: it opens with tildes too and keeps every line of its content.
     *
     * @param \Djot\Node\Node $parent
     * @param array<string> $lines
     * @param int $start
     */
    protected function tryParseRawBlock(Node $parent, array $lines, int $start): ?int
    {
        $opener = $this->fencedBlockParser->parseRawBlockOpener($lines[$start]);
        $consumed = $opener === null ? null : $this->tryParseCodeBlock($parent, $lines, $start);
        if ($opener === null || $consumed === null) {
            return null;
        }
        $children = $parent->getChildren();
        $last = (int)array_key_last($children);
        $code = $children[$last];
        if ($code instanceof CodeBlock) {
            $raw = new RawBlock($code->getContent(), $opener['format']);
            $raw->setAttributes($code->getAttributes());
            $parent->replaceChild($last, $raw);
        }

        return $consumed;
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

    /**
     * @param string|null $sentinel The character `DjotHtml` stands in for an authored U+FFFD.
     */
    public function markReplacementCharacters(?string $sentinel): self
    {
        $this->replacementSentinel = $sentinel;

        return $this;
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

    /**
     * The library with the heading labels of `DjotHeadingIdTracker`.
     */
    protected function extractHeadingReferences(Document $document): void
    {
        $this->authoredReferenceKeys = array_fill_keys(array_keys($this->references), true);
        $this->applyNoteIds($document);
        $tracker = new DjotHeadingIdTracker($this->djotInline, $this->headingIdTransformer, $this->replacementSentinel);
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
                $label = preg_replace('/\s+/', ' ', trim($plain)) ?? $plain;
                $labels[] = $label;
                $this->generatedHeadings[$label] ??= $child->getFoldedAttribute('id') === null;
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
        if ($key === null || $this->getReference($key) !== null) {
            return null;
        }

        $collapsed = $node->getReferenceLabel() === '';

        if ($key === '' && (!$collapsed || !$node instanceof Link || $this->collapsedKey($node, '') === '')) {
            return null;
        }

        return [$collapsed && $node instanceof Link ? $this->collapsedKey($node, $key) : $key, $collapsed];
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
        if (preg_match(self::REFERENCE_DEFINITION, $lines[$start], $match) !== 1) {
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

        $line = DjotAttributeLines::untag($match[1] . ' ' . $destination);

        return parent::tryParseReferenceDefinition([$line], 0) === null ? null : $end - $start;
    }

    /**
     * @var array{int, int, bool}|null The start line and line count of a refused attribute run, and whether a dedent refused it.
     */
    private ?array $refusedLines = null;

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
