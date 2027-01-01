<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use Djot\Node\Block\Heading;
use Djot\Node\Block\Paragraph;
use Djot\Node\Inline\Image;
use Djot\Node\Inline\Link;
use Djot\Node\Inline\SoftBreak;
use Djot\Node\Inline\Text;
use Djot\Node\Node;
use Djot\Parser\InlineParser;
use WeakMap;

/**
 * Reads inline content as djot.js 0.3.2 does, in place of the library's own inline parser: the reference library
 * decides Djot syntax in the 0.2 hub.
 *
 * @internal
 */
final class DjotInlineParser extends InlineParser
{
    /**
     * @var string A text whose characters open no inline event.
     */
    private const PLAIN = '/\A(?:[^"\'*<[\\\\^_`{~.:-]++|\.(?!\.\.)|:(?![\w+-]+:)|-(?!-))*+\z/';

    /**
     * @var int How many lines take no attributes: djot.js reads the lines of a refused block attribute run without them.
     */
    private int $attributeFreeLines = 0;

    /**
     * @var \WeakMap<\Djot\Node\Node, array<string>> The id of each inline attribute set read in a container, applied
     *   or not; djot.js reserves it for heading ids either way (carve#7053).
     */
    public WeakMap $attributeIds;

    /**
     * @var \WeakMap<\Djot\Node\Inline\Link|\Djot\Node\Inline\Image, string> The authored `][label]{attributes}` of each reference.
     */
    public WeakMap $referenceSources;

    /**
     * @var \WeakMap<\Djot\Node\Block\Paragraph, int>
     */
    private WeakMap $firstLines;

    private DjotReferenceText $referenceText;

    /**
     * @var array<\Djot\Node\Inline\SoftBreak>
     */
    private array $headingBreaks = [];

    public function __construct(private readonly DjotBlockParser $djotBlocks)
    {
        parent::__construct($djotBlocks);
        $this->attributeIds = new WeakMap();
        $this->firstLines = new WeakMap();
        $this->referenceSources = new WeakMap();
        $this->referenceText = new DjotReferenceText();
    }

    /**
     * The line breaks that end the last heading, which the library removes.
     *
     * @return array<\Djot\Node\Inline\SoftBreak>
     */
    public function takeHeadingBreaks(): array
    {
        $breaks = $this->headingBreaks;
        $this->headingBreaks = [];

        return $breaks;
    }

    /**
     * The next paragraph begins with the given number of lines of a refused block attribute run.
     */
    public function withoutAttributesInLines(int $lines): void
    {
        $this->attributeFreeLines = $lines;
    }

    /**
     * @param \Djot\Node\Node $parent
     * @param string $text
     * @param int $sourceLine
     * @param array<int, int>|null $sourceLineMap
     * @param int|null $sourceColumn
     * @param bool $endsLine
     * @param array<int, int>|null $segmentBreaks
     */
    public function parse(
        Node $parent,
        string $text,
        int $sourceLine = 0,
        ?array $sourceLineMap = null,
        ?int $sourceColumn = null,
        bool $endsLine = true,
        ?array $segmentBreaks = null,
    ): void {
        if ($parent instanceof Paragraph && !$parent->hasChildren()) {
            $this->firstLines[$parent] = $sourceLine;
        }
        $text = $this->djotBlocks->authoredTabs($text, $sourceLine, $sourceLineMap);
        $text = DjotAttributeLines::untag($text) . ($endsLine ? "\n" : '');
        $attributeFreeEnd = $this->attributeFreeLines > 0 ? $this->refusedRunEnd($text) : 0;
        $this->attributeFreeLines = 0;
        if ($attributeFreeEnd === 0 && preg_match(self::PLAIN, $text) === 1) {
            $this->appendLines($parent, $text);

            return;
        }
        $tree = new DjotInlineTree($parent, $text, $this->referenceText, $this->djotBlocks, $this);
        $tree->build((new DjotInlineMatcher($text, $attributeFreeEnd))->matches());
        if ($parent instanceof Heading) {
            $this->referenceText->keep($parent);
            $nodes = $parent->getChildren();
            for ($last = count($nodes) - 1; ($nodes[$last] ?? null) instanceof SoftBreak; $last--) {
                $this->headingBreaks[] = $nodes[$last];
            }
        }
        foreach ($tree->references as $reference) {
            $this->referenceSources[$reference->node] = substr($text, $reference->labelEnd, $reference->end - $reference->labelEnd);
            $this->resolve($reference, $sourceLine);
        }
    }

    /**
     * The source line a paragraph starts at.
     */
    public function firstLine(Node $paragraph): ?int
    {
        return $paragraph instanceof Paragraph ? $this->firstLines[$paragraph] ?? null : null;
    }

    /**
     * The nodes of a text without inline markup.
     */
    private function appendLines(Node $parent, string $text): void
    {
        if (str_ends_with($text, "\n")) {
            $text = rtrim(substr($text, 0, -1), ' ');
        }
        foreach (explode("\n", $text) as $index => $line) {
            if ($index > 0) {
                $parent->appendChild(new SoftBreak());
            }
            if ($line !== '') {
                $parent->appendChild(new Text($line));
            }
        }
    }

    /**
     * The text of a heading's implicit reference.
     */
    public function headingKey(Heading $heading): string
    {
        return $this->referenceText->kept($heading);
    }

    public function reserveId(Node $container, string $id): void
    {
        // Appended in place: a copy per id is quadratic.
        $this->attributeIds[$container] ??= [];
        $this->attributeIds[$container][] = $id;
    }

    public function moveAttributeIds(Node $from, Node $to): void
    {
        foreach ($this->attributeIds[$from] ?? [] as $id) {
            $this->reserveId($to, $id);
        }
    }

    /**
     * PHP turns a decimal array key into an int, which the library's typed methods reject and its merges renumber. A
     * leading space keeps it a string, and HTML reads the same name.
     */
    public static function attributeKey(string|int $key): string
    {
        return is_numeric($key) && (string)(int)$key === (string)$key ? ' ' . $key : (string)$key;
    }

    public static function normalizeLabel(string $label): string
    {
        return preg_replace('/[ \t\r\n]+/', ' ', trim($label, " \t\r\n")) ?? $label;
    }

    private function refusedRunEnd(string $text): int
    {
        $end = 0;
        $length = strlen($text);
        for ($line = 0; $line < $this->attributeFreeLines && $end < $length; $line++) {
            $end += strcspn($text, "\n", $end) + 1;
        }

        return min($end, $length);
    }

    private function resolve(DjotInlineReference $reference, int $line): void
    {
        $node = $reference->node;
        if ($this->djotBlocks->defersReferences()) {
            $link = $node instanceof Link ? $node : new Link();
            $link->setAttributes($node->getAttributes());
            $this->djotBlocks->deferReference($link, $reference->key, $line, $reference->start + 1);
            if ($node instanceof Image) {
                $this->djotBlocks->transferDeferredReference($link, $node);
            }

            return;
        }
        $definition = $this->djotBlocks->getReference($reference->key);
        if ($definition === null) {
            return;
        }
        $node instanceof Image ? $node->setSource($definition->url) : $node->setDestination($definition->url);
        foreach ($definition->attributes as $key => $value) {
            if (!$node->hasAttribute((string)$key)) {
                $node->setAttribute((string)$key, (string)$value);
            }
        }
    }
}
