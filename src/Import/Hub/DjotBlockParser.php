<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use Closure;
use Djot\Node\Block\BlockNode;
use Djot\Node\Block\Div;
use Djot\Node\Block\Footnote;
use Djot\Node\Block\ListBlock;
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

    private ?string $spaceMarker = null;

    public function __construct()
    {
        parent::__construct();
        $this->inlineParser = new DjotInlineParser($this);
        $this->fencedBlockParser = new DjotFencedBlockParser();
        // The library's own test for a line that ends a list instead of continuing its paragraph.
        $opensBlock = Closure::bind(fn (string $line): bool => $this->opensBlock($line), $this, BlockParser::class);
        $this->listParser = new DjotListParser($opensBlock);
        $this->labels = new WeakMap();
        $this->ownClasses = new WeakMap();
    }

    /**
     * djot.js lets a reference link's own class replace the class of its definition, as every other key does; the
     * library joins the two.
     */
    public function parse(string $input): Document
    {
        $document = parent::parse($input);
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
        $consumed = $this->readBlockAttributes($lines, $start);
        $body = $this->bodies[array_key_last($this->bodies)] ?? null;
        if ($consumed !== null && $body !== null && $body[0] && $start + $consumed === $body[1]) {
            $this->noteTrailing = [$this->pendingAttributes, $this->pendingAttributeSourceLines];
        }

        return $consumed;
    }

    /**
     * @var array<array{bool, int}> Per open container: whether it is a note body, and its line count.
     */
    private array $bodies = [];

    /**
     * @var array{array<string, mixed>, array<string>}|null The attributes that end a note body with no line after them.
     */
    private ?array $noteTrailing = null;

    /**
     * @param \Djot\Node\Node $parent
     * @param array<string> $lines
     * @param int $indent
     * @param array<int>|null $lineMap
     */
    protected function parseBlocks(Node $parent, array $lines, int $indent, ?array $lineMap = null): void
    {
        $this->bodies[] = [$parent instanceof Footnote, count($lines)];
        try {
            parent::parseBlocks($parent, $lines, $indent, $lineMap);
        } finally {
            array_pop($this->bodies);
        }
    }

    /**
     * djot.js gives the attributes above a note to the note, and passes attributes that end its body without a blank
     * line to the next block; the library keeps the first for the next block and drops the second.
     *
     * @param array<string> $lines
     * @param int $start
     * @param \Djot\Node\Node|null $parent
     * @param array<int>|null $lineMap
     */
    protected function tryParseFootnoteDefinition(array $lines, int $start, ?Node $parent = null, ?array $lineMap = null): ?int
    {
        $attributed = $parent !== null && $this->pendingAttributes !== [];
        $this->noteTrailing = null;
        $consumed = parent::tryParseFootnoteDefinition($lines, $start, $parent, $lineMap);
        if ($consumed !== null && $parent !== null) {
            [$this->pendingAttributes, $this->pendingAttributeSourceLines] = $this->noteTrailing ?? [[], []];
            $this->recordAttributedNote($lines[$start], $attributed ? ($lineMap[$start] ?? $start) + 1 : null);
        }
        $this->noteTrailing = null;

        return $consumed;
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
