<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use Djot\Node\Block\Heading;
use Djot\Node\Inline\Image;
use Djot\Node\Inline\Link;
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
     * @var int Where attributes may start again: djot.js reparses the lines of a refused block attribute run without them.
     */
    private int $attributeFreeLines = 0;

    private ?int $attributeFreeOffset = null;

    /**
     * @var \WeakMap<\Djot\Node\Node, array<string>> The id of each inline attribute set read in a container, applied
     *   or not; djot.js reserves it for heading ids either way (carve#7053).
     */
    public WeakMap $attributeIds;

    /**
     * @var \WeakMap<\Djot\Node\Inline\Link|\Djot\Node\Inline\Image, string> The authored `][label]{attributes}` of each reference.
     */
    public WeakMap $referenceSources;

    private DjotReferenceText $referenceText;

    public function __construct(private readonly DjotBlockParser $djotBlocks)
    {
        parent::__construct($djotBlocks);
        $this->attributeIds = new WeakMap();
        $this->referenceSources = new WeakMap();
        $this->referenceText = new DjotReferenceText();
    }

    /**
     * The next paragraph begins with the given number of lines of a refused block attribute run.
     */
    public function withoutAttributesInLines(int $lines, ?int $firstLineEnd = null): void
    {
        $this->attributeFreeLines = $lines;
        $this->attributeFreeOffset = $firstLineEnd;
    }

    public function parse(
        Node $parent,
        string $text,
        int $sourceLine = 0,
        ?array $sourceLineMap = null,
        ?int $sourceColumn = null,
        bool $endsLine = true,
    ): void {
        $text = DjotAttributeLines::untagText($text) . ($endsLine ? "\n" : '');
        $attributeFreeEnd = $this->attributeFreeLines > 0 ? $this->refusedRunEnd($text) : 0;
        $this->attributeFreeLines = 0;
        $this->attributeFreeOffset = null;
        $tree = new DjotInlineTree($parent, $text, $this->referenceText, $this->djotBlocks, $this);
        $tree->build((new DjotInlineMatcher($text, $attributeFreeEnd))->matches());
        if ($parent instanceof Heading) {
            $this->referenceText->keep($parent);
        }
        foreach ($tree->references as $reference) {
            $this->referenceSources[$reference->node] = substr($text, $reference->labelEnd, $reference->end - $reference->labelEnd);
            $this->resolve($reference, $sourceLine);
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
        $ids = $this->attributeIds[$container] ?? [];
        $ids[] = $id;
        $this->attributeIds[$container] = $ids;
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
        if ($this->attributeFreeOffset !== null) {
            return min($this->attributeFreeOffset, strlen($text));
        }
        $end = 0;
        for ($line = 0; $line < $this->attributeFreeLines && $end < strlen($text); $line++) {
            $end += strcspn($text, "\n", $end) + 1;
        }

        return min($end, strlen($text));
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
