<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use Closure;
use Djot\Node\Block\BlockNode;
use Djot\Node\Block\DefinitionDescription;
use Djot\Node\Block\DefinitionList;
use Djot\Node\Block\DefinitionTerm;
use Djot\Node\Block\Div;
use Djot\Node\Block\Footnote;
use Djot\Node\Block\ListBlock;
use Djot\Node\Block\ListItem;
use Djot\Node\Document;
use Djot\Node\Inline\Image;
use Djot\Node\Inline\Link;
use Djot\Node\Node;
use Djot\Parser\BlockParser;
use Djot\Parser\Utility\AttributeParser;
use Djot\Parser\Utility\IndentationHelper;
use Djot\Util\StringUtil;
use WeakMap;

/**
 * The library block parser with the djot.js autolinks of `DjotInlineParser` and the djot.js list markers of
 * `DjotListParser`.
 */
final class DjotBlockParser extends BlockParser
{
    /**
     * @var \WeakMap<\Djot\Node\Inline\Link|\Djot\Node\Inline\Image, string> The reference label of each reference link and image.
     */
    private WeakMap $labels;

    /**
     * @var \WeakMap<\Djot\Node\Inline\Link|\Djot\Node\Inline\Image, string> The class a reference link or image carries itself.
     */
    private WeakMap $ownClasses;

    /**
     * The one-based source line of each footnote definition that carried block attributes, by label; a later
     * definition of the label replaces an earlier one (carve-js#5833).
     *
     * @var array<string, int>
     */
    public array $attributedNotes = [];

    /**
     * @var array<array{key: string, before: int}> The authored place of each top-level definition among Djot blocks.
     */
    public array $notePositions = [];

    private ?string $spaceMarker = null;

    /**
     * @var \WeakMap<\Djot\Node\Node, array<array{int, \Djot\Node\Block\Footnote}>> Each note by its container.
     */
    private WeakMap $notes;

    private DjotInlineParser $djotInline;

    public function __construct()
    {
        parent::__construct();
        $this->inlineParser = $this->djotInline = new DjotInlineParser($this);
        $this->fencedBlockParser = new DjotFencedBlockParser();
        // The library's own test for a line that ends a list instead of continuing its paragraph.
        $opensBlock = Closure::bind(fn (string $line): bool => $this->opensBlock($line), $this, BlockParser::class);
        $this->listParser = new DjotListParser($opensBlock);
        $this->labels = new WeakMap();
        $this->ownClasses = new WeakMap();
        $this->notes = new WeakMap();
        $this->notePositions = [];
    }

    /**
     * djot.js lets a reference link's own class replace the class of its definition, as every other key does; the
     * library joins the two.
     */
    public function parse(string $input): Document
    {
        $this->notes = new WeakMap();
        $this->djotInline->attributeIds = new WeakMap();
        $document = parent::parse($input);
        $this->carried = null;
        $positions = [];
        foreach ($this->notes[$document] ?? [] as [$before, $note]) {
            // A later definition replaces an earlier one in the library; only its final authored place survives.
            $key = $note->getLabel();
            unset($positions[$key]);
            $positions[$key] = ['key' => $key, 'before' => $before];
        }
        $this->notePositions = array_values($positions);
        DjotNoteHeadingIds::apply($document, $this->notes, $this->djotInline->attributeIds);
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
     * Whether the image names a reference the document does not define; djot.js renders it as `<img>` without `alt`
     * and `src`.
     */
    public function hasUndefinedReference(Image $image): bool
    {
        return isset($this->labels[$image]) && $this->getReference($this->labels[$image]) === null;
    }

    /**
     * The reference key of a reference link, or null for an inline link.
     */
    public function referenceKey(Link $node): ?string
    {
        return $this->labels[$node] ?? null;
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
     * djot.js reads `[label]:url` without a space as a reference definition; the library needs the space.
     *
     * @param array<string> $lines
     * @param int $start
     */
    protected function tryParseReferenceDefinition(array $lines, int $start): ?int
    {
        if (preg_match('/\A([ \t]*\[[^\]]*\]:)([^ \t]+)\z/', $lines[$start], $match) === 1) {
            $lines[$start] = $match[1] . ' ' . $match[2];
        }

        return parent::tryParseReferenceDefinition($lines, $start);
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
        if (preg_match('/^\^[ \t]+/', $lines[$start], $lead) === 1) {
            $lines[$start] = '^ ' . substr($lines[$start], strlen($lead[0]));
        }

        return parent::tryParseCaption($parent, $lines, $start);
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
        $carried = $this->takeCarried($lines, $start);
        if ($carried !== null) {
            [$this->pendingAttributes, $this->pendingAttributeSourceLines] = $carried;
        }
        $consumed = $this->readBlockAttributes($lines, $start);
        $continues = $start > 0 && $lines[$start - 1] === '' && $this->sourceIndex($start - 1) < 0
            && $this->continuesParagraph($this->sourceIndex($start));
        if ($consumed !== null && $start + $consumed === count($lines) && !$continues) {
            $this->carried = [$this->pendingAttributes, $this->pendingAttributeSourceLines, $this->sourceIndex($start + $consumed - 1)];
        }

        return $consumed;
    }

    /**
     * djot.js passes attributes that end a container body, a div before its closing fence included, to the next block
     * unless a blank line comes first (0.1, carve#7127); the library drops them at the end of the body. The next block
     * is the next item when the list goes on.
     *
     * @var array{array<string, string>, array<string>, int}|null The attributes, their source lines and the source line they end on.
     */
    private ?array $carried = null;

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
        $this->lineMaps[] = $lineMap;
        try {
            $carried = $parent instanceof ListItem && $lines !== [] ? $this->takeCarried($lines, 0) : null;
            foreach ($carried[0] ?? [] as $key => $value) {
                $parent->setAttribute($key, $value);
            }
            parent::parseBlocks($parent, $lines, $indent, $lineMap);
        } finally {
            array_pop($this->lineMaps);
        }
    }

    /**
     * The carried attributes when no blank line, `>` markers aside, separates them from line `$start` of the body.
     *
     * @param array<string> $lines
     * @param int $start
     *
     * @return array{array<string, string>, array<string>}|null
     */
    private function takeCarried(array $lines, int $start): ?array
    {
        $carried = $this->carried;
        $this->carried = null;
        if ($carried === null) {
            return null;
        }
        $at = $this->sourceIndex($start);
        if ($at < 0 || $carried[2] < 0) {
            $blank = $start > 0 && IndentationHelper::isBlankLine($lines[$start - 1]);
        } else {
            $blank = false;
            for ($i = $carried[2] + 1; $i < $at && !$blank; $i++) {
                $blank = trim($this->sourceLines[$i] ?? '', " \t>") === '';
            }
        }

        return $blank ? null : [$carried[0], $carried[1]];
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
        $attributed = $parent !== null && $this->pendingAttributes !== [];
        $before = $parent === null ? 0 : count($parent->getChildren());
        $consumed = parent::tryParseFootnoteDefinition($lines, $start, $parent, $lineMap);
        if ($consumed !== null && $parent !== null) {
            $this->placeNote($parent, $before, $lines[$start]);
            $this->pendingAttributes = [];
            $this->pendingAttributeSourceLines = [];
            $this->recordAttributedNote($lines[$start], $attributed ? ($lineMap[$start] ?? $start) + 1 : null);
        }

        return $consumed;
    }

    /**
     * djot.js starts an empty term and a list in its description when a description marker holds only a list marker.
     * The PHP library instead makes the marker a term, and gives `: +` a separate continuation meaning. Feed its
     * definition reader the equivalent empty-term block with a nested list; keep a map back to the original lines.
     *
     * @param \Djot\Node\Node $parent
     * @param array<string> $lines
     * @param int $start
     * @param array<int>|null $lineMap
     */
    protected function tryParseDjotDefinitionList(Node $parent, array $lines, int $start, ?array $lineMap = null): ?int
    {
        $changed = false;
        $end = $start;
        while (isset($lines[$end]) && ($lines[$end] === '' || str_contains(': \t', $lines[$end][0]))) {
            if (preg_match('/^: +([-*+]|[0-9]+[.)]) *$/', $lines[$end]) === 1) {
                $changed = true;
            }
            $end++;
        }
        if (!$changed) {
            return $this->oneTermPerItem($parent, parent::tryParseDjotDefinitionList($parent, $lines, $start, $lineMap));
        }
        $view = [];
        $map = [];
        $origin = [];
        for ($at = $start; $at < $end; $at++) {
            $line = $lines[$at];
            if (preg_match('/^: +([-*+]|[0-9]+[.)]) *$/', $line, $match) === 1) {
                foreach ([':', '', '  ' . $match[1]] as $replacement) {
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
        $consumed = $this->oneTermPerItem($parent, parent::tryParseDjotDefinitionList($parent, $view, 0, $map));

        return $consumed === null ? null : $origin[$consumed - 1] + 1 - $start;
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

        return $consumed;
    }

    /**
     * Where the note the line defines sits among the blocks of its container, for its heading ids (carve#7053).
     */
    private function placeNote(Node $parent, int $before, string $line): void
    {
        preg_match('/^\[\^([^\]]+)\]:/', ltrim($line, " \t"), $matches);
        $note = $this->footnotes[StringUtil::normalizeLabel($matches[1] ?? '')] ?? null;
        if ($note instanceof Footnote) {
            $placed = $this->notes[$parent] ?? [];
            $placed[] = [$before, $note];
            $this->notes[$parent] = $placed;
        }
    }

    /**
     * Records the line of a footnote definition whose block attributes the library drops; null clears the label.
     */
    private function recordAttributedNote(string $line, ?int $sourceLine): void
    {
        preg_match('/^\[\^([^\]]+)\]:/', ltrim($line, " \t"), $matches);
        $label = StringUtil::normalizeLabel($matches[1] ?? '');
        unset($this->attributedNotes[$label]);
        if ($sourceLine !== null) {
            $this->attributedNotes[$label] = $sourceLine;
        }
    }

    /**
     * @param array<string> $lines
     * @param int $start
     */
    private function readBlockAttributes(array $lines, int $start): ?int
    {
        $this->refusedRun = null;
        $line = $lines[$start];
        if (!str_starts_with($line, '{') || preg_match('/^\{\s*\}\s*$/', $line) === 1 || AttributeParser::findEnd($line) !== null) {
            return parent::tryParseBlockAttributes($lines, $start);
        }
        $count = count($lines);
        for ($i = $start + 1; $i < $count; $i++) {
            if (preg_match('/^[ \t]/', $lines[$i]) !== 1 || IndentationHelper::isBlankLine($lines[$i])) {
                break;
            }
            if (preg_match('/\}\s*$/', $lines[$i]) === 1) {
                $consumed = parent::tryParseBlockAttributes($lines, $start);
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

        return parent::tryParseParagraph($parent, $lines, $start, $lineMap, $firstLine);
    }
}
